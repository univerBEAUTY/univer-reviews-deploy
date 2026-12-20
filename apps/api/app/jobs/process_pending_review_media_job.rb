# Cron (config/sidekiq.yml): trata mídia que ainda não passou pelo
# ProcessReviewMediaJob, inclusive a enviada antes de ele existir.
class ProcessPendingReviewMediaJob < ApplicationJob
  queue_as :imports

  LIMIT = 30

  def perform
    Workspace.active.find_each do |workspace|
      ids = with_workspace_rls(workspace.id) do
        ReviewMedium.unprocessed.where(workspace_id: workspace.id).order(:created_at).limit(LIMIT).pluck(:id)
      end
      ids.each { |id| ProcessReviewMediaJob.perform_later(id, workspace.id) }
    end
  end
end
