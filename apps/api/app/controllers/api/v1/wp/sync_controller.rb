module Api
  module V1
    module Wp
      class SyncController < ApplicationController
        # GET /api/v1/wp/ping
        # Lightweight auth probe used by the WP plugin's "Testar conexão" button.
        # Returns workspace identity so the plugin can confirm the key + workspace
        # combination resolves to the right tenant.
        def ping
          render json: {
            ok: true,
            workspace: {
              id: current_workspace.id,
              slug: current_workspace.slug,
              name: current_workspace.name,
            },
            ts: Time.current.iso8601,
          }
        end

        # GET /api/v1/wp/reviews
        # Pull endpoint for the WP plugin's bidirectional sync. Returns approved
        # reviews optionally filtered by `since` (ISO 8601) and paginated by
        # `per_page` (max 200). The plugin calls this on a cron to pull
        # SaaS-originated reviews back into WooCommerce comments.
        def reviews
          scope = current_workspace.reviews.where(status: "approved")

          if params[:since].present?
            since = Time.parse(params[:since])
            scope = scope.where("updated_at >= ?", since)
          end

          per_page = [[params[:per_page].to_i, 1].max, 200].min
          per_page = 100 if per_page.zero?
          page     = [params[:page].to_i, 1].max

          reviews = scope.order(updated_at: :desc)
                        .limit(per_page)
                        .offset((page - 1) * per_page)
                        .includes(:product, :review_media)

          render json: {
            data: reviews.map { |r|
              has_photo = r.review_media.any? { |m| m.type == "image" }
              has_video = r.review_media.any? { |m| m.type == "video" }
              {
                id:                   r.id,
                external_id:          r.external_id,
                product_external_id:  r.product&.platform_product_id,
                product_name:         r.product&.title,
                author_name:          r.author_name,
                author_email:         r.author_email,
                rating:               r.rating,
                title:                r.title,
                body:                 r.body,
                status:               r.status,
                # Fields below feed the Univer Loyalty bridge in the WP plugin
                # — has_photo/video drive media bonuses, is_verified_purchase
                # drives the verified-buyer bonus. Including them here means
                # the loyalty integration works off the existing hourly pull
                # without needing a separate webhook channel.
                has_photo:            has_photo,
                has_video:            has_video,
                is_verified_purchase: r.is_verified_purchase,
                created_at:           r.created_at&.iso8601,
                updated_at:           r.updated_at&.iso8601,
              }
            },
            meta: {
              page:     page,
              per_page: per_page,
              count:    reviews.size,
            },
          }
        rescue ArgumentError
          render json: { error: "invalid_param", message: "since must be ISO 8601" }, status: :bad_request
        end

        # POST /api/v1/wp/sync
        #
        # Two shapes share this route:
        #   - with `external_id` → the WP plugin pushing ONE review the moment it
        #     is posted (Univer_SaaS_Sync::push_review_to_saas). Upserted by
        #     (source "woo", external_id) and answered with `review_id`, which the
        #     plugin stores so later status changes / replies find the row.
        #   - without it → legacy "sync everything" (queues the WooCommerce jobs).
        #
        # Before this, the per-review push hit the legacy branch and 500'd on the
        # job enqueue, so nothing posted in WooCommerce since Oct/2026 reached the
        # SaaS.
        def sync
          require_write!

          return upsert_review_from_wp if params[:external_id].present?

          begin
            WooCommerceSyncJob.perform_later(current_workspace.id)
            WooCommerceImportJob.perform_later(current_workspace.id, nil)
          rescue StandardError => e
            Rails.logger.error("wp#sync enqueue failed: #{e.class}: #{e.message}")
            render json: { error: "queue_unavailable" }, status: :service_unavailable
            return
          end

          render json: { message: "WordPress sync queued (products + reviews)" }
        end

        # PATCH /api/v1/wp/reviews/:id/status
        # WP plugin proxies WordPress comment status changes (approve/hold/spam/trash)
        # into the SaaS via this endpoint. Maps to the same logic as
        # POST /api/v1/reviews/:id/status but accepts PATCH because that's what
        # the plugin sends.
        def update_status
          require_write!

          review = current_workspace.reviews.find(params[:id])
          new_status = params.require(:status)
          valid_statuses = %w[approved rejected hidden spam pending]

          unless valid_statuses.include?(new_status)
            render json: { error: "invalid_status", valid: valid_statuses }, status: :bad_request
            return
          end

          old_status = review.status
          review.update!(
            status: new_status,
            approved_at: new_status == "approved" ? Time.current : review.approved_at
          )

          if new_status == "approved" && old_status != "approved"
            RewardGrantJob.perform_later(review.id)
          end

          AuditLog.record(
            workspace: current_workspace,
            action: "review.status_changed_from_wp",
            entity: review,
            metadata: { from: old_status, to: new_status },
            request: request
          )

          render json: { data: { id: review.id, status: review.status } }
        end

        # POST /api/v1/wp/reviews/:id/reply
        # WP plugin pushes admin replies authored in WordPress (parent_id =
        # the review comment, content = the reply body) back to the SaaS.
        def add_reply
          require_write!

          review = current_workspace.reviews.find(params[:id])

          body = params.require(:body).to_s[0, 4_000]
          if body.blank?
            render json: { error: "missing_body" }, status: :bad_request
            return
          end

          author_name = params[:author_name].to_s[0, 120].presence || "Suporte"

          reply = review.replies.create!(
            workspace:    current_workspace,
            body:         body,
            author_name:  author_name,
            is_ai_generated: false,
            is_published: true
          )

          AuditLog.record(
            workspace: current_workspace,
            action: "review.reply_added_from_wp",
            entity: review,
            metadata: { reply_id: reply.id },
            request: request
          )

          render json: { data: { id: reply.id, review_id: review.id } }, status: :created
        end

        private

        WP_PUSH_STATUSES = %w[pending approved].freeze
        # Link de vídeo que o cliente colou na avaliação (Instagram, TikTok, YouTube, Kwai, Facebook).
        WP_VIDEO_URL = %r{\Ahttps://([a-z0-9-]+\.)*(instagram\.com|tiktok\.com|youtube\.com|youtu\.be|kwai\.com|facebook\.com|fb\.watch)/\S+\z}i

        def upsert_review_from_wp
          rating = params.require(:rating).to_i
          unless (1..5).cover?(rating)
            render json: { error: "invalid_rating" }, status: :bad_request
            return
          end

          external_id = params[:external_id].to_s[0, 64]
          product     = find_or_create_wp_product
          review      = current_workspace.reviews.find_or_initialize_by(source: "woo", external_id: external_id)
          created     = review.new_record?

          attrs = {
            product:              product || review.product,
            rating:               rating,
            body:                 params[:body].to_s.strip[0, 4_000].presence,
            title:                params[:title].to_s.strip[0, 200].presence,
            author_name:          params[:author_name].to_s.strip[0, 120].presence,
            author_email:         params[:author_email].to_s.strip.downcase[0, 254].presence,
            is_verified_purchase: ActiveModel::Type::Boolean.new.cast(params[:is_verified_purchase]) == true,
            imported_at:          Time.current,
          }
          # Moderation decided in the SaaS wins: only a new or still-pending row
          # takes the status the plugin sends.
          if created || review.pending?
            wanted = params[:status].to_s
            attrs[:status] = WP_PUSH_STATUSES.include?(wanted) ? wanted : "pending"
          end
          if created && params[:created_at].present?
            begin
              attrs[:created_at] = Time.iso8601(params[:created_at].to_s)
            rescue ArgumentError
              # keep NOW() when the plugin sends an unparsable date
            end
          end

          video_url = params[:video_url].to_s.strip[0, 500]
          if video_url.match?(WP_VIDEO_URL)
            attrs[:metadata] = (review.metadata.presence || {}).merge("video_url" => video_url)
          end

          review.assign_attributes(attrs)
          review.save!

          if created && ENV["ANTHROPIC_API_KEY"].present? && ENV["ANTHROPIC_API_KEY"] != "SET_ME_LATER"
            begin
              AiModerateJob.perform_later(review.id)
            rescue StandardError => e
              # A queue outage must not lose the review: it is saved, moderation can run later.
              Rails.logger.error("wp#sync AiModerateJob enqueue failed: #{e.class}: #{e.message}")
            end
          end

          render json: { review_id: review.id, status: review.status, created: created },
                 status: created ? :created : :ok
        end

        def find_or_create_wp_product
          pid = params[:product_external_id].to_s.strip
          return nil if pid.blank?

          current_workspace.products.find_by(platform: "woocommerce", platform_product_id: pid) ||
            current_workspace.products.find_by(platform_product_id: pid) ||
            begin
              title = params[:product_name].to_s.strip[0, 255].presence || "Produto #{pid}"
              current_workspace.products.create!(platform: "woocommerce", platform_product_id: pid, title: title)
            rescue ActiveRecord::RecordInvalid, ActiveRecord::RecordNotUnique
              current_workspace.products.find_by(platform_product_id: pid)
            end
        end
      end
    end
  end
end
