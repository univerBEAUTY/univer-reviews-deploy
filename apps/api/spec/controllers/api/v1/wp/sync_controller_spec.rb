require "rails_helper"

RSpec.describe Api::V1::Wp::SyncController, type: :request do
  let!(:workspace) { create(:workspace) }
  let!(:raw_key)   { "unvr_#{SecureRandom.hex(32)}" }
  let!(:api_key) do
    create(:workspace_api_key,
           workspace: workspace,
           key_hash: Digest::SHA256.hexdigest(raw_key),
           key_prefix: raw_key[0, 8],
           scopes: "read,write")
  end
  let!(:product) { create(:product, workspace: workspace, platform: "woocommerce", platform_product_id: "22791") }

  let(:headers) do
    {
      "Authorization" => "Bearer #{raw_key}",
      "Content-Type"  => "application/json",
      "Accept"        => "application/json",
    }
  end

  let(:payload) do
    {
      external_id:          "34414",
      product_external_id:  "22791",
      product_name:         "Emulsão Oxidante Express 20Vol. 900ml",
      rating:               5,
      title:                "",
      body:                 "",
      author_name:          "Cliente",
      author_email:         "Cliente@Example.com",
      is_verified_purchase: true,
      source:               "woocommerce",
      status:               "pending",
      created_at:           "2026-12-12T10:54:37Z",
    }
  end

  before do
    allow_any_instance_of(ApplicationController).to receive(:set_rls_workspace)
  end

  describe "POST /api/v1/wp/sync with a single review" do
    it "creates the review and returns its id" do
      expect {
        post "/api/v1/wp/sync", params: payload.to_json, headers: headers
      }.to change { Review.count }.by(1)

      expect(response).to have_http_status(:created)
      body   = JSON.parse(response.body)
      review = Review.find(body["review_id"])
      expect(review.source).to eq("woo")
      expect(review.external_id).to eq("34414")
      expect(review.product).to eq(product)
      expect(review.status).to eq("pending")
      expect(review.body).to be_nil
      expect(review.author_email).to eq("cliente@example.com")
      expect(review.is_verified_purchase).to be(true)
      expect(review.created_at.utc.iso8601).to eq("2026-12-12T10:54:37Z")
    end

    it "is idempotent on repeat push (retry)" do
      post "/api/v1/wp/sync", params: payload.to_json, headers: headers
      expect {
        post "/api/v1/wp/sync", params: payload.to_json, headers: headers
      }.not_to change { Review.count }
      expect(response).to have_http_status(:ok)
    end

    it "does not overwrite a moderation decision taken in the SaaS" do
      post "/api/v1/wp/sync", params: payload.to_json, headers: headers
      review = Review.find(JSON.parse(response.body)["review_id"])
      review.update!(status: "rejected")

      post "/api/v1/wp/sync", params: payload.merge(status: "approved").to_json, headers: headers
      expect(review.reload.status).to eq("rejected")
    end

    it "creates the product when the SaaS does not know it yet" do
      expect {
        post "/api/v1/wp/sync",
             params: payload.merge(product_external_id: "99999", product_name: "Produto novo").to_json,
             headers: headers
      }.to change { Product.count }.by(1)
      expect(Product.find_by!(platform_product_id: "99999").title).to eq("Produto novo")
    end

    it "keeps the video link the customer pasted" do
      post "/api/v1/wp/sync",
           params: payload.merge(video_url: "https://www.instagram.com/reel/abc123/").to_json,
           headers: headers
      review = Review.find(JSON.parse(response.body)["review_id"])
      expect(review.metadata["video_url"]).to eq("https://www.instagram.com/reel/abc123/")
    end

    it "ignores a link that is not a known video site" do
      post "/api/v1/wp/sync", params: payload.merge(video_url: "https://evil.example/x").to_json, headers: headers
      review = Review.find(JSON.parse(response.body)["review_id"])
      expect(review.metadata.to_h["video_url"]).to be_nil
    end

    it "rejects an invalid rating" do
      post "/api/v1/wp/sync", params: payload.merge(rating: 9).to_json, headers: headers
      expect(response).to have_http_status(:bad_request)
    end

    it "requires a write key" do
      api_key.update!(scopes: "read")
      post "/api/v1/wp/sync", params: payload.to_json, headers: headers
      expect(response).to have_http_status(:forbidden)
    end
  end
end
