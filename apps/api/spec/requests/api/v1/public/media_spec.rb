require "rails_helper"

# Foto e vídeo de cliente entregues pelo nosso domínio. Antes, a API devolvia
# um endereço da AWS que não existe e toda mídia enviada pelo widget quebrava.
RSpec.describe "Public review media", type: :request do
  include ActiveSupport::Testing::TimeHelpers

  let!(:workspace) { create(:workspace) }
  let!(:product)   { create(:product, workspace: workspace) }
  let(:review)     { create(:review, :approved, workspace: workspace, product: product) }
  let(:storage)    { instance_double(StorageService) }

  before do
    allow_any_instance_of(ApplicationController).to receive(:set_rls_workspace)
    allow(StorageService).to receive(:new).and_return(storage)
  end

  def medium!(on: review, **attrs)
    ReviewMedium.create!({ review: on, workspace: workspace, type: "image",
                           storage_key: "workspaces/#{workspace.id}/reviews/#{on.id}/a.jpg",
                           url: "https://univer-media.s3.us-east-1.amazonaws.com/quebrado.jpg" }.merge(attrs))
  end

  def path(link) = URI(link).request_uri

  def stored(key, type: "image/jpeg", body: "bytes", **extra)
    allow(storage).to receive(:download).with(key, **extra)
      .and_return({ body: body, content_type: type, content_range: "bytes 0-4/9" })
  end

  it "serve a foto de avaliação aprovada sem login, com cache curto" do
    m = medium!
    expect(m.url).to include("/api/v1/public/media/#{workspace.id}/#{m.id}/file.jpg")
    stored(m.storage_key, range: nil)

    get path(m.url)

    expect(response).to have_http_status(:ok)
    expect(response.media_type).to eq("image/jpeg")
    expect(response.headers["Cache-Control"]).to include("public").and include("max-age=3600")
    expect(response.headers["Cross-Origin-Resource-Policy"]).to eq("cross-origin")
  end

  it "usa as versões tratadas quando existem" do
    m = medium!(display_key: "workspaces/x/a-display.jpg", thumb_key: "workspaces/x/a-thumb.jpg")
    stored("workspaces/x/a-thumb.jpg", range: nil)

    get path(m.thumb_url)

    expect(response).to have_http_status(:ok)
  end

  it "vídeo: responde a Range com 206 em partes de até 2 MB (iPhone e avanço)" do
    m = medium!(type: "video", display_key: "workspaces/x/v-display.mp4")
    expect(m.url).to end_with("file.mp4")
    expect(m.thumb_url).to be_nil
    stored("workspaces/x/v-display.mp4", type: "video/mp4", range: "bytes=0-2097151")

    get path(m.url), headers: { "Range" => "bytes=0-" }

    expect(response).to have_http_status(:partial_content)
    expect(response.headers["Content-Range"]).to eq("bytes 0-4/9")
    expect(response.headers["Accept-Ranges"]).to eq("bytes")
  end

  it "mídia de avaliação não aprovada só abre com o link da equipe, e sem cache" do
    pending_review = create(:review, workspace: workspace, product: product, status: "pending")
    m = medium!(on: pending_review)
    stored(m.storage_key, range: nil)

    get path(m.url)
    expect(response).to have_http_status(:not_found)

    get path(m.staff_url)
    expect(response).to have_http_status(:ok)
    expect(response.headers["Cache-Control"]).to include("no-store")
  end

  it "o link da equipe vence e não serve para outra mídia" do
    other = create(:review, workspace: workspace, product: product, status: "rejected")
    a = medium!(on: other)
    b = medium!(on: other, storage_key: "workspaces/#{workspace.id}/reviews/#{other.id}/b.jpg")
    link = path(a.staff_url)

    get path(b.url), params: { t: a.staff_token }
    expect(response).to have_http_status(:not_found)

    travel_to(13.hours.from_now) { get link }
    expect(response).to have_http_status(:not_found)
  end

  it "não entrega outro tipo de arquivo, id inválido ou mídia de outra loja" do
    m = medium!
    stored(m.storage_key, type: "text/html", range: nil)
    get path(m.url)
    expect(response).to have_http_status(:not_found)

    get "/api/v1/public/media/#{create(:workspace).id}/#{m.id}/file.jpg"
    expect(response).to have_http_status(:not_found)

    get "/api/v1/public/media/x/y/file.jpg"
    expect(response).to have_http_status(:not_found)
  end

  it "mídia importada mantém o endereço de origem" do
    m = medium!(storage_key: "external:https://imgs.example.com/1.png",
                url: "https://imgs.example.com/1.png", thumb_url: "https://imgs.example.com/1s.png")

    expect([m.url, m.thumb_url, m.staff_url]).to eq(%w[https://imgs.example.com/1.png https://imgs.example.com/1s.png https://imgs.example.com/1.png])
  end

  describe ProcessReviewMediaJob, if: ReviewMediaProcessor.available? do
    it "gera as versões, grava as medidas e não repete" do
      m    = medium!
      file = Rails.root.join("spec/fixtures/media/celular.jpg").binread
      allow(storage).to receive(:download).with(m.storage_key).and_return({ body: file, content_type: "image/jpeg" })
      sent = {}
      allow(storage).to receive(:upload) { |key:, body:, content_type:| sent[key] = [body.read.bytesize, content_type] }

      2.times { described_class.perform_now(m.id, workspace.id) }

      m.reload
      expect(m.processed_at).to be_present
      expect([m.width, m.height]).to eq([400, 800])
      expect(sent.keys).to contain_exactly(m.display_key, m.thumb_key)
      expect(m.thumb_url).to end_with("/thumb.jpg")
    end

    it "arquivo ilegível: desiste após 3 tentativas e mantém o original" do
      m = medium!
      allow(storage).to receive(:download).and_return({ body: "não é imagem", content_type: "image/jpeg" })

      4.times { described_class.perform_now(m.id, workspace.id) }

      expect(m.reload).to have_attributes(processed_at: nil, process_attempts: 3, display_key: nil)
      expect(m.url).to end_with("/file.jpg")
    end
  end
end
