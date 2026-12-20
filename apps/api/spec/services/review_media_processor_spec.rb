require "rails_helper"
require "tmpdir"

RSpec.describe ReviewMediaProcessor, if: ReviewMediaProcessor.available? do
  around { |example| Dir.mktmpdir { |dir| @dir = dir; example.run } }

  def fixture(name) = Rails.root.join("spec/fixtures/media", name).to_s

  it "gira a foto do celular, gera a miniatura e tira o EXIF (GPS)" do
    expect(File.binread(fixture("celular.jpg"))).to include("GPSFAKE")

    r = described_class.new(fixture("celular.jpg"), @dir).image

    expect([r.width, r.height]).to eq([400, 800]) # original 800x400 com orientação 6
    expect(File.binread(r.display)).not_to include("GPSFAKE")
    expect(File.binread(r.thumb)).not_to include("Exif")
    expect(File.size(r.thumb)).to be < File.size(r.display)
  end

  it "converte vídeo HEVC do iPhone em MP4/H.264 com capa e duração, sem a localização" do
    r = described_class.new(fixture("iphone.mov"), @dir).video

    codec = `ffprobe -v error -select_streams v:0 -show_entries stream=codec_name -of csv=p=0 #{r.display}`.strip
    tags  = `ffprobe -v error -show_entries format_tags -of json #{r.display}`
    expect(codec).to eq("h264")
    expect(tags).not_to include("-23.5")
    expect(r.duration).to eq(2)
    expect(r.height).to be > r.width
    expect(File.binread(r.thumb, 2).b).to eq("\xFF\xD8".b)
  end

  it "recusa playlist disfarçada de vídeo" do
    path = File.join(@dir, "x.mp4")
    File.write(path, "#EXTM3U\n#EXTINF:1,\nhttp://127.0.0.1:1/segredo.ts\n")

    expect { described_class.new(path, @dir).video }.to raise_error(described_class::Error)
  end
end
