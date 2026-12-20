# Versões tratadas das fotos e vídeos que clientes enviam (ProcessReviewMediaJob):
#   display_key — foto até 1600px sem EXIF, ou vídeo em MP4/H.264
#   thumb_key   — miniatura da foto, ou capa do vídeo
# O original continua em storage_key.
class AddProcessingToReviewMedia < ActiveRecord::Migration[8.0]
  def change
    add_column :review_media, :display_key, :string
    add_column :review_media, :thumb_key, :string
    add_column :review_media, :processed_at, :timestamptz
    add_column :review_media, :process_attempts, :integer, null: false, default: 0
    add_index  :review_media, :created_at, where: "processed_at IS NULL",
                                           name: "index_review_media_unprocessed"
  end
end
