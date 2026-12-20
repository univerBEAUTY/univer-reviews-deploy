module Api
  module V1
    module Public
      # GET /api/v1/public/media/:workspace_id/:id/:file
      #
      # Entrega foto e vídeo de cliente a partir do armazenamento, pelo nosso
      # domínio (mesma razão do BrandAssetsController: o bucket é interno).
      # `file` é "file.<ext>" ou "thumb.<ext>"; o que é lido do bucket vem
      # sempre da linha do banco, nunca da URL.
      #
      # Mídia de avaliação aprovada é pública. A das demais só abre com o token
      # temporário que a API entrega à equipe (ReviewMedium#staff_url).
      class MediaController < ApplicationController
        skip_before_action :set_current_workspace

        UUID_RE = /\A[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i
        TYPES   = %w[image/jpeg image/png image/webp image/gif video/mp4 video/webm video/quicktime].freeze
        # Teto por resposta parcial: o navegador pede o resto conforme toca, e
        # um vídeo de 25 MB não fica inteiro na memória do Puma.
        CHUNK   = 2.megabytes

        def show
          return head(:not_found) unless [params[:workspace_id], params[:id]].all? { |v| v.to_s.match?(UUID_RE) }

          set_rls_workspace(params[:workspace_id])
          medium = ReviewMedium.includes(:review).find_by(id: params[:id], workspace_id: params[:workspace_id])
          return head(:not_found) unless medium&.hosted? && visible?(medium)

          key = params[:file].start_with?("thumb") ? medium.thumb_key : (medium.display_key || medium.storage_key)
          return head(:not_found) if key.blank?

          deliver(medium, key)
        end

        private

        def visible?(medium)
          medium.review&.approved? || medium.valid_staff_token?(params[:t])
        end

        def deliver(medium, key)
          range = requested_range
          obj   = StorageService.new.download(key, range: range)
          return head(:not_found) unless obj && TYPES.include?(obj[:content_type])

          # Uma hora: recusar a avaliação depois tira a foto do ar em pouco tempo.
          response.set_header("Cache-Control", medium.review.approved? ? "public, max-age=3600" : "private, no-store")
          response.set_header("Accept-Ranges", "bytes")
          response.set_header("X-Content-Type-Options", "nosniff")
          response.set_header("Cross-Origin-Resource-Policy", "cross-origin")
          response.set_header("Content-Security-Policy", "default-src 'none'; sandbox")
          response.set_header("Content-Range", obj[:content_range]) if range

          send_data obj[:body], type: obj[:content_type], disposition: "inline",
                                status: range ? :partial_content : :ok
        rescue Aws::S3::Errors::InvalidRange
          head :range_not_satisfiable
        end

        # Só a forma simples "bytes=inicio-[fim]", que é a que players usam.
        # Qualquer outra recebe o arquivo inteiro, como a RFC 9110 permite.
        def requested_range
          m = request.headers["Range"].to_s.match(/\Abytes=(\d+)-(\d*)\z/)
          return nil unless m

          first = m[1].to_i
          last  = m[2].present? ? m[2].to_i : Float::INFINITY
          return nil if last < first

          "bytes=#{first}-#{[last, first + CHUNK - 1].min.to_i}"
        end
      end
    end
  end
end
