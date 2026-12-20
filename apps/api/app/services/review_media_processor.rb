require "open3"
require "json"

# Gera as versões que a loja exibe a partir do arquivo que a cliente enviou:
#   foto  → JPEG até 1600px, na orientação certa, e miniatura de 480px
#   vídeo → MP4/H.264 até 1280px (toca em qualquer navegador) e capa em JPEG
# Nenhuma versão leva os metadados do original: foto de celular traz o GPS.
class ReviewMediaProcessor
  class Error < StandardError; end

  Result = Struct.new(:display, :thumb, :width, :height, :duration, keyword_init: true)

  CPU_LIMIT = 600 # segundos de CPU por chamada
  # Arquivo enviado pela internet: só leitura local e só formatos esperados,
  # para uma playlist disfarçada de vídeo não fazer o ffmpeg abrir outra URL.
  VIDEO_INPUT = %w[-protocol_whitelist file,pipe -format_whitelist mov,mp4,m4a,3gp,3g2,mj2,matroska,webm].freeze
  IMAGE_INPUT = %w[-protocol_whitelist file,pipe].freeze

  # EXIF orientation → filtros do ffmpeg.
  ORIENTATION = {
    2 => "hflip", 3 => "hflip,vflip", 4 => "vflip",
    5 => "transpose=0", 6 => "transpose=1", 7 => "transpose=3", 8 => "transpose=2"
  }.freeze

  def self.available? = system("ffmpeg", "-version", out: File::NULL, err: File::NULL) || false

  def initialize(path, dir)
    @path = path
    @dir  = dir
  end

  def image
    turn    = ORIENTATION[jpeg_orientation]
    display = out("display.jpg")
    thumb   = out("thumb.jpg")
    still(display, [turn, fit(1600)], IMAGE_INPUT + %w[-noautorotate])
    still(thumb, [fit(480)], [], display)
    info = probe(display)
    Result.new(display: display, thumb: thumb, width: info[:width], height: info[:height])
  end

  def video
    display = out("display.mp4")
    thumb   = out("thumb.jpg")
    ffmpeg(*VIDEO_INPUT, "-i", @path, "-map", "0:v:0", "-map", "0:a:0?", "-map_metadata", "-1",
           "-vf", fit(1280), "-c:v", "libx264", "-preset", "veryfast", "-crf", "25", "-pix_fmt", "yuv420p",
           "-c:a", "aac", "-b:a", "96k", "-ac", "2", "-movflags", "+faststart", display)
    info = probe(display)
    # Um pouco depois do começo: o primeiro quadro costuma ser preto ou tremido.
    still(thumb, [fit(720)], ["-ss", [1.0, info[:duration].to_f / 3].min.round(2).to_s], display)
    Result.new(display: display, thumb: thumb, width: info[:width], height: info[:height], duration: info[:duration]&.round)
  end

  private

  def out(name) = File.join(@dir, name)

  def fit(max)
    "scale=w='min(#{max},iw)':h='min(#{max},ih)':force_original_aspect_ratio=decrease:force_divisible_by=2"
  end

  def still(target, filters, input_args, source = @path)
    ffmpeg(*input_args, "-i", source, "-map_metadata", "-1", "-frames:v", "1",
           "-vf", filters.compact.join(","), "-q:v", "4", "-update", "1", target)
  end

  def ffmpeg(*args)
    _out, err, status = Open3.capture3("ffmpeg", "-nostdin", "-v", "error", "-y", "-timelimit", CPU_LIMIT.to_s, "-threads", "2", *args)
    raise Error, err.to_s.lines.last(2).join.strip.presence || "ffmpeg saiu com #{status.exitstatus}" unless status.success?
  end

  def probe(file)
    json, _err, status = Open3.capture3("ffprobe", "-v", "error", "-select_streams", "v:0",
                                        "-show_entries", "stream=width,height:format=duration", "-of", "json", file)
    raise Error, "ffprobe falhou" unless status.success?

    data = JSON.parse(json)
    { width: data.dig("streams", 0, "width"), height: data.dig("streams", 0, "height"),
      duration: data.dig("format", "duration")&.to_f }
  end

  # Lê a orientação direto do EXIF: o ffmpeg só passou a respeitá-la em versões
  # recentes, e a da imagem Docker não é garantida.
  def jpeg_orientation
    head = File.binread(@path, 128 * 1024).to_s.b
    return 1 unless head.start_with?("\xFF\xD8".b)

    exif = head.index("Exif\0\0".b) or return 1
    tiff = head.byteslice(exif + 6, head.bytesize)
    u16, u32 = tiff.start_with?("II".b) ? %w[v V] : %w[n N]
    ifd   = tiff.byteslice(4, 4).unpack1(u32)
    count = tiff.byteslice(ifd, 2).unpack1(u16)
    count.times do |i|
      entry = tiff.byteslice(ifd + 2 + i * 12, 12)
      return entry.byteslice(8, 2).unpack1(u16) if entry.byteslice(0, 2).unpack1(u16) == 0x0112
    end
    1
  rescue StandardError
    1 # EXIF corrompido: melhor exibir sem girar do que não exibir
  end
end
