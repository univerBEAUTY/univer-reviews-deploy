class ReviewMedium < ApplicationRecord
  self.table_name = "review_media"

  belongs_to :review
  belongs_to :workspace

  TYPES = %w[image video].freeze
  MAX_PROCESS_ATTEMPTS = 3
  # Objetos no nosso bucket. Mídia importada (Ryviu etc.) usa "external:<url>".
  HOSTED_PREFIX = "workspaces/".freeze
  STAFF_LINK_TTL = 12.hours

  validates :storage_key, presence: true
  validates :type,        inclusion: { in: TYPES }

  scope :images, -> { where(type: "image") }
  scope :videos, -> { where(type: "video") }
  scope :unprocessed, -> {
    where(processed_at: nil)
      .where("storage_key LIKE ?", "#{HOSTED_PREFIX}%")
      .where("process_attempts < ?", MAX_PROCESS_ATTEMPTS)
  }

  def image? = type == "image"
  def video? = type == "video"
  def hosted? = storage_key.to_s.start_with?(HOSTED_PREFIX)

  # A coluna `url` gravada no upload apontava para o bucket, que o navegador não
  # alcança (o endpoint do MinIO é interno). Arquivo nosso sai sempre pelo proxy
  # público (Public::MediaController); importado mantém a URL de origem.
  def url
    hosted? ? proxy_url("file", display_key || storage_key) : super
  end

  # nil para vídeo ainda sem capa: quem exibe decide o que mostrar.
  def thumb_url
    return super unless hosted?
    return proxy_url("thumb", thumb_key) if thumb_key
    video? ? nil : url
  end

  # Link temporário para a equipe ver mídia de avaliação ainda não aprovada.
  def staff_url       = with_staff_token(url)
  def staff_thumb_url = with_staff_token(thumb_url)

  def staff_token
    self.class.staff_verifier.generate(id, expires_in: STAFF_LINK_TTL)
  end

  def valid_staff_token?(token)
    token.present? && self.class.staff_verifier.verified(token.to_s) == id
  end

  def self.staff_verifier = Rails.application.message_verifier(:review_media)

  private

  def proxy_url(variant, key)
    base = ENV.fetch("API_URL", "https://api.univerreviews.com").chomp("/")
    "#{base}/api/v1/public/media/#{workspace_id}/#{id}/#{variant}#{File.extname(key)}"
  end

  def with_staff_token(link)
    return link if link.nil? || !hosted? || review.approved?
    "#{link}?t=#{CGI.escape(staff_token)}"
  end
end
