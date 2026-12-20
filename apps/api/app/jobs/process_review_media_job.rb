require "tmpdir"

# Trata uma foto ou vídeo de cliente (ver ReviewMediaProcessor). Até terminar, a
# API já entrega o original; depois, `url` e `thumb_url` passam para as versões novas.
class ProcessReviewMediaJob < ApplicationJob
  queue_as :imports

  def perform(medium_id, workspace_id)
    medium = with_workspace_rls(workspace_id) do
      ReviewMedium.unprocessed.find_by(id: medium_id, workspace_id: workspace_id)&.tap do |m|
        m.increment!(:process_attempts)
      end
    end
    return unless medium

    # Download, ffmpeg e upload fora da transação: levam minutos num vídeo.
    changes = Dir.mktmpdir { |dir| process(medium, dir) }
    with_workspace_rls(workspace_id) { medium.update!(changes.merge(processed_at: Time.current)) }
  rescue ReviewMediaProcessor::Error => e
    # Arquivo que o ffmpeg não lê: não adianta o Sidekiq insistir. O cron tenta
    # até MAX_PROCESS_ATTEMPTS e o original continua no ar.
    Rails.logger.warn("[review-media] #{medium_id} não processada: #{e.message}")
  end

  private

  def process(medium, dir)
    storage = StorageService.new
    object  = storage.download(medium.storage_key)
    raise ReviewMediaProcessor::Error, "arquivo não encontrado no armazenamento" unless object

    source = File.join(dir, "original#{File.extname(medium.storage_key)}")
    File.binwrite(source, object[:body])

    processor = ReviewMediaProcessor.new(source, dir)
    result    = medium.video? ? processor.video : processor.image
    base      = medium.storage_key.delete_suffix(File.extname(medium.storage_key))
    display   = "#{base}-display#{File.extname(result.display)}"
    thumb     = "#{base}-thumb.jpg"

    upload(storage, display, result.display, medium.video? ? "video/mp4" : "image/jpeg")
    upload(storage, thumb, result.thumb, "image/jpeg")

    { display_key: display, thumb_key: thumb, width: result.width, height: result.height, duration_sec: result.duration }
  end

  def upload(storage, key, path, type)
    File.open(path, "rb") { |io| storage.upload(key: key, body: io, content_type: type) }
  end
end
