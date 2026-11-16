<?php
/**
 * "Avaliar pedido" — botão na lista de pedidos do cliente.
 *
 * Ao clicar, abre um popup com os produtos daquele pedido; cada produto tem um
 * botão que leva direto para a área de avaliações da página dele (#reviews).
 *
 * Por que aqui e não no wc-account-genius: aquele plugin é de terceiro
 * (MeuMouse) e qualquer atualização sobrescreveria a alteração. Usamos o hook
 * `woocommerce_my_account_my_orders_column_order-actions`, que ele já respeita,
 * então nada precisa ser editado lá.
 *
 * @package Univer_Reviews
 */

defined( 'ABSPATH' ) || exit;

class Univer_Reviews_Avaliar_Pedido {

	const REST_NS = 'univer-reviews/v1';

	public static function init() {
		// Assume a coluna de ações do pedido (o template chama este hook e,
		// quando existe, ele substitui o conteúdo padrão da coluna).
		add_action( 'woocommerce_my_account_my_orders_column_order-actions', array( __CLASS__, 'render_actions' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render_modal' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_widget' ) );
	}

	/**
	 * Carrega o widget do UniverReviews na página de pedidos.
	 *
	 * Normalmente ele só entra em página de produto (via shortcode). Aqui a
	 * avaliação acontece dentro do popup, então o script precisa estar
	 * disponível na conta do cliente.
	 */
	public static function enqueue_widget() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) { return; }
		if ( wp_script_is( 'univer-reviews-widget', 'enqueued' ) ) { return; }
		wp_enqueue_script(
			'univer-reviews-widget',
			UNIVER_WIDGET_CDN,
			array(),
			UNIVER_VERSION,
			array( 'strategy' => 'defer', 'in_footer' => true )
		);
	}

	/**
	 * Mesma configuração que o shortcode usa, para o widget dentro do popup
	 * sair idêntico ao da página do produto.
	 *
	 * @return array<string,string>
	 */
	private static function widget_config() {
		return array(
			'workspace-id'      => (string) get_option( 'univer_workspace_id', '' ),
			'api-url'           => (string) get_option( 'univer_api_url', defined( 'UNIVER_API_URL' ) ? UNIVER_API_URL : '' ),
			'layout'            => (string) get_option( 'univer_widget_layout', 'default' ),
			'locale'            => (string) get_option( 'univer_widget_locale', 'pt-BR' ),
			'theme-color'       => (string) get_option( 'univer_widget_theme_color', '#d4a850' ),
			'star-color'        => (string) get_option( 'univer_widget_star_color', '#fbbf24' ),
			'star-shape'        => (string) get_option( 'univer_widget_star_shape', 'star' ),
			// dentro do popup o foco é avaliar: sem aba de perguntas
			'show-qa'           => 'false',
			'show-write-review' => 'true',
		);
	}

	/* ─────────────── coluna de ações ─────────────── */

	/**
	 * Redesenha a coluna: as ações padrão do WooCommerce + "Avaliar pedido".
	 *
	 * @param WC_Order $order
	 */
	public static function render_actions( $order ) {
		// 1) ações nativas, com a mesma marcação que o tema usa
		$actions = wc_get_account_orders_actions( $order );
		if ( ! empty( $actions ) ) {
			foreach ( $actions as $key => $action ) {
				printf(
					'<a href="%s" class="btn btn-outline-primary btn-sm rounded-3 button-loading %s">%s</a>',
					esc_url( $action['url'] ),
					sanitize_html_class( $key ),
					esc_html( $action['name'] )
				);
			}
		}

		// 2) nosso botão — só quando há produto avaliável no pedido
		if ( ! self::order_has_reviewable( $order ) ) {
			return;
		}
		printf(
			'<button type="button" class="btn btn-sm rounded-3 uvr-open" data-order="%d">%s</button>',
			(int) $order->get_id(),
			esc_html__( 'Avaliar pedido', 'univer-reviews' )
		);
	}

	/**
	 * Status em que faz sentido pedir avaliação: o cliente pagou e o pedido
	 * seguiu adiante. Ficam de fora os não pagos (pendente, aguardando),
	 * os desfeitos (cancelado, reembolsado, malsucedido) e os que o cliente
	 * não chegou a receber (falha na entrega, devolvido).
	 *
	 * Ajustável via filtro `univer_reviews_avaliar_statuses`.
	 *
	 * @return string[]
	 */
	public static function allowed_statuses() {
		$statuses = array_merge(
			wc_get_is_paid_statuses(),          // processing, completed
			array(
				'separacao',        // Em separação
				'enviado',          // Pedido enviado
				'entregue',         // Pedido entregue
				'uvf-shipped',      // Postado
				'uvf-in-transit',   // Em trânsito
				'uvf-out-delivery', // Saiu para entrega
			)
		);
		return array_values( array_unique( apply_filters( 'univer_reviews_avaliar_statuses', $statuses ) ) );
	}

	/** O pedido está pago E tem ao menos um produto que ainda existe? */
	private static function order_has_reviewable( $order ) {
		if ( ! $order instanceof WC_Order ) { return false; }

		if ( ! in_array( $order->get_status(), self::allowed_statuses(), true ) ) {
			return false;
		}

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$pid = $item->get_product_id();
			if ( $pid && 'product' === get_post_type( $pid ) ) { return true; }
		}
		return false;
	}

	/* ─────────────── REST: produtos do pedido ─────────────── */

	public static function routes() {
		register_rest_route(
			self::REST_NS,
			'/order-items/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'order_items' ),
				'permission_callback' => array( __CLASS__, 'can_read_order' ),
			)
		);
	}

	/** Só o dono do pedido (ou quem administra a loja) pode ler. */
	public static function can_read_order( WP_REST_Request $req ) {
		$order = wc_get_order( absint( $req['id'] ) );
		if ( ! $order ) { return false; }
		if ( current_user_can( 'manage_woocommerce' ) ) { return true; }
		return is_user_logged_in() && (int) $order->get_user_id() === get_current_user_id();
	}

	public static function order_items( WP_REST_Request $req ) {
		$order = wc_get_order( absint( $req['id'] ) );
		$out   = array();
		if ( ! $order ) { return rest_ensure_response( $out ); }

		// mesma regra do botão: pedido não pago não devolve nada
		if ( ! in_array( $order->get_status(), self::allowed_statuses(), true ) ) {
			return rest_ensure_response( $out );
		}

		$vistos = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$pid = $item->get_product_id();
			if ( ! $pid || isset( $vistos[ $pid ] ) ) { continue; }   // 1 linha por produto
			$product = wc_get_product( $pid );
			if ( ! $product ) { continue; }
			$vistos[ $pid ] = true;

			$img = wp_get_attachment_image_src( $product->get_image_id(), 'thumbnail' );
			$out[] = array(
				'id'    => $pid,
				'nome'  => html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ),
				'foto'  => $img ? $img[0] : wc_placeholder_img_src( 'thumbnail' ),
				// leva direto para a área de avaliações. O ?avaliar=1 é obrigatório:
				// sem ele, produto com zero avaliações não renderiza a aba e o
				// cliente cairia numa página sem onde escrever.
				'link'  => add_query_arg( 'avaliar', '1', get_permalink( $pid ) ) . '#reviews',
			);
		}
		return rest_ensure_response( $out );
	}

	/* ─────────────── popup ─────────────── */

	public static function render_modal() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) { return; }
		?>
<div class="uvr-modal" id="uvr-modal" hidden aria-hidden="true" role="dialog" aria-modal="true"
     aria-labelledby="uvr-modal-title">
  <div class="uvr-backdrop" data-close></div>
  <div class="uvr-box" role="document">
    <button type="button" class="uvr-x" data-close aria-label="<?php esc_attr_e( 'Fechar', 'univer-reviews' ); ?>">&times;</button>
    <span class="uvr-eyebrow"><?php esc_html_e( 'Sua opinião', 'univer-reviews' ); ?></span>
    <h3 id="uvr-modal-title"><?php esc_html_e( 'Avaliar produtos do pedido', 'univer-reviews' ); ?></h3>
    <p class="uvr-sub"><?php esc_html_e( 'Escolha um produto para deixar sua avaliação.', 'univer-reviews' ); ?></p>
    <div class="uvr-list" id="uvr-list"></div>
  </div>
</div>

<?php /* 2º nível: o widget do UniverReviews, com o formulário já aberto */ ?>
<div class="uvr-modal uvr-modal--wide" id="uvr-widget-modal" hidden aria-hidden="true" role="dialog" aria-modal="true">
  <div class="uvr-backdrop" data-wclose></div>
  <div class="uvr-box uvr-box--wide" role="document">
    <button type="button" class="uvr-x" data-wclose aria-label="<?php esc_attr_e( 'Fechar', 'univer-reviews' ); ?>">&times;</button>
    <button type="button" class="uvr-back" data-wback>&larr; <?php esc_html_e( 'Voltar', 'univer-reviews' ); ?></button>
    <div class="uvr-wprod">
      <img id="uvr-wimg" src="" alt="" width="46" height="46">
      <span id="uvr-wnome"></span>
    </div>
    <div class="uvr-wbody" id="uvr-wbody"></div>
  </div>
</div>

<style>
#uvr-modal{--uvr-ink:#0A0A0A;--uvr-soft:#4A4A4A;--uvr-muted:#8A8A8A;--uvr-line:#E8E8E8;--uvr-cta:#10b981;
  --uvr-font:'Levenim MT','Levenim Regular',ui-sans-serif,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  position:fixed;inset:0;z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px}
#uvr-modal[hidden]{display:none}
#uvr-modal,#uvr-modal *{font-family:var(--uvr-font) !important;box-sizing:border-box}
.uvr-backdrop{position:absolute;inset:0;background:rgba(10,10,10,.55);backdrop-filter:blur(3px);
  animation:uvrFade .2s ease}
.uvr-box{position:relative;background:#fff;border-radius:20px;width:100%;max-width:470px;
  max-height:82vh;overflow-y:auto;padding:30px 30px 24px;
  box-shadow:0 30px 70px -30px rgba(0,0,0,.5);animation:uvrUp .26s cubic-bezier(.2,.7,.3,1)}
@keyframes uvrFade{from{opacity:0}to{opacity:1}}
@keyframes uvrUp{from{opacity:0;transform:translateY(14px) scale(.985)}to{opacity:1;transform:none}}
.uvr-x{position:absolute;top:14px;right:16px;width:34px;height:34px;border:0;background:transparent;
  font-size:26px;line-height:1;color:var(--uvr-muted);cursor:pointer;border-radius:50%;padding:0}
.uvr-x:hover{background:#F4F4F4;color:var(--uvr-ink)}
.uvr-eyebrow{display:block;font-size:10px;font-weight:700;letter-spacing:.22em;text-transform:uppercase;
  color:var(--uvr-muted);margin-bottom:8px}
#uvr-modal h3{margin:0 0 6px;font-size:21px;font-weight:700;color:var(--uvr-ink);letter-spacing:-.02em;line-height:1.25}
.uvr-sub{margin:0 0 20px;font-size:13px;color:var(--uvr-soft);line-height:1.5}
.uvr-list{display:flex;flex-direction:column;gap:10px}
.uvr-item{display:flex;align-items:center;gap:14px;padding:12px;border:1px solid var(--uvr-line);
  border-radius:14px;transition:border-color .18s ease,box-shadow .18s ease}
.uvr-item:hover{border-color:#D2D2D2;box-shadow:0 6px 18px -12px rgba(0,0,0,.28)}
.uvr-item img{width:58px;height:58px;border-radius:10px;object-fit:cover;flex:none;background:#F4F4F4}
.uvr-nome{flex:1;min-width:0;font-size:14px;font-weight:700;color:var(--uvr-ink);line-height:1.32;
  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;text-overflow:ellipsis}
.uvr-go{flex:none;background:var(--uvr-cta);color:#fff;border:0;border-radius:999px;
  padding:10px 18px;font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;
  text-decoration:none;white-space:nowrap;transition:opacity .16s ease,transform .16s ease;
  box-shadow:0 8px 18px -10px rgba(16,185,129,.8)}
.uvr-go:hover{opacity:.9;transform:translateY(-1px);color:#fff}
/* 2º nível — widget */
#uvr-widget-modal{--uvr-ink:#0A0A0A;--uvr-soft:#4A4A4A;--uvr-muted:#8A8A8A;--uvr-line:#E8E8E8;--uvr-cta:#10b981;
  --uvr-font:'Levenim MT','Levenim Regular',ui-sans-serif,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px}
#uvr-widget-modal[hidden]{display:none}
#uvr-widget-modal,#uvr-widget-modal *{font-family:var(--uvr-font) !important;box-sizing:border-box}
.uvr-box--wide{max-width:860px;padding:26px 28px 24px}
.uvr-back{position:absolute;top:16px;left:20px;border:0;background:transparent;cursor:pointer;padding:6px 8px;
  font-size:12px;font-weight:700;color:var(--uvr-muted);border-radius:8px}
.uvr-back:hover{background:#F4F4F4;color:var(--uvr-ink)}
.uvr-wprod{display:flex;align-items:center;gap:12px;margin:22px 0 18px;padding-bottom:16px;
  border-bottom:1px solid var(--uvr-line)}
.uvr-wprod img{width:46px;height:46px;border-radius:10px;object-fit:cover;background:#F4F4F4;flex:none}
.uvr-wprod span{font-size:15px;font-weight:700;color:var(--uvr-ink);line-height:1.3;
  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.uvr-wbody{min-height:180px}
.uvr-empty,.uvr-loading{padding:26px 0;text-align:center;color:var(--uvr-muted);font-size:13px}
.uvr-spin{width:22px;height:22px;margin:0 auto 10px;border:2px solid var(--uvr-line);
  border-top-color:var(--uvr-ink);border-radius:50%;animation:uvrRot .6s linear infinite}
@keyframes uvrRot{to{transform:rotate(360deg)}}
@media(max-width:480px){
  .uvr-box{padding:26px 20px 20px;max-height:88vh}
  .uvr-item{gap:11px;padding:10px}
  .uvr-item img{width:50px;height:50px}
  .uvr-go{padding:9px 14px;font-size:10px}
}
@media (prefers-reduced-motion:reduce){#uvr-modal *{animation:none !important;transition:none !important}}
/* Botão na linha do pedido.
   A célula é flex e os botões empilham, então a margem tem de ser a MESMA
   do botão nativo (0 5px 7px 0) — qualquer margin-left desalinha a coluna. */
.woocommerce-orders-table__cell .uvr-open,
td .uvr-open{
  background:var(--uvr-cta,#10b981) !important;color:#fff !important;border:0 !important;
  font-weight:600;margin:0 5px 7px 0 !important;
}
.uvr-open:hover{opacity:.9;color:#fff !important}
</style>

<script>
(function(){
  var modal = document.getElementById('uvr-modal');
  if(!modal) return;
  var lista = document.getElementById('uvr-list');
  var REST  = <?php echo wp_json_encode( esc_url_raw( rest_url( self::REST_NS . '/order-items/' ) ) ); ?>;
  var NONCE = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
  var ultimoFoco = null;
  var cache = {};

  function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/"/g,'&quot;');}

  function abrir(){ modal.hidden=false; modal.setAttribute('aria-hidden','false');
    document.body.style.overflow='hidden'; modal.querySelector('.uvr-x').focus(); }
  function fechar(){ modal.hidden=true; modal.setAttribute('aria-hidden','true');
    document.body.style.overflow=''; if(ultimoFoco) ultimoFoco.focus(); }

  function pintar(itens){
    if(!itens || !itens.length){
      lista.innerHTML = '<p class="uvr-empty"><?php echo esc_js( __( 'Nenhum produto disponível para avaliação neste pedido.', 'univer-reviews' ) ); ?></p>';
      return;
    }
    lista.innerHTML = itens.map(function(p){
      return '<div class="uvr-item">'
        + '<img src="'+esc(p.foto)+'" alt="" loading="lazy" width="58" height="58">'
        + '<span class="uvr-nome" title="'+esc(p.nome)+'">'+esc(p.nome)+'</span>'
        + '<button type="button" class="uvr-go" data-pid="'+esc(p.id)+'" data-nome="'+esc(p.nome)+'"'
        +   ' data-foto="'+esc(p.foto)+'" data-link="'+esc(p.link)+'">'
        +   '<?php echo esc_js( __( 'Avaliar', 'univer-reviews' ) ); ?></button>'
        + '</div>';
    }).join('');
  }

  document.addEventListener('click', function(e){
    var btn = e.target.closest('.uvr-open');
    if(btn){
      e.preventDefault();
      ultimoFoco = btn;
      var id = btn.getAttribute('data-order');
      abrir();
      if(cache[id]){ pintar(cache[id]); return; }
      lista.innerHTML = '<div class="uvr-loading"><div class="uvr-spin"></div><?php echo esc_js( __( 'Carregando produtos…', 'univer-reviews' ) ); ?></div>';
      fetch(REST + id, { credentials:'same-origin', headers:{'X-WP-Nonce':NONCE} })
        .then(function(r){ if(!r.ok) throw 0; return r.json(); })
        .then(function(j){ cache[id]=j; pintar(j); })
        .catch(function(){
          lista.innerHTML = '<p class="uvr-empty"><?php echo esc_js( __( 'Não foi possível carregar os produtos.', 'univer-reviews' ) ); ?></p>';
        });
      return;
    }
    if(e.target.closest('[data-close]')){ fechar(); }

    /* ── 2º nível: abre o widget do UniverReviews para o produto ── */
    var go = e.target.closest('.uvr-go');
    if(go){ e.preventDefault(); abrirWidget(go); }
    if(e.target.closest('[data-wclose]')){ fecharWidget(true); }
    if(e.target.closest('[data-wback]')){ fecharWidget(false); abrir(); }
  });

  document.addEventListener('keydown', function(e){
    if(e.key !== 'Escape') return;
    if(!wmodal.hidden){ fecharWidget(true); return; }
    if(!modal.hidden){ fechar(); }
  });

  /* ─────────── widget de avaliação ─────────── */
  var wmodal = document.getElementById('uvr-widget-modal');
  var wbody  = document.getElementById('uvr-wbody');
  var CFG    = <?php echo wp_json_encode( self::widget_config() ); ?>;

  function fecharWidget(soltarScroll){
    wmodal.hidden = true; wmodal.setAttribute('aria-hidden','true');
    wbody.innerHTML = '';                        // descarta o widget anterior
    if(soltarScroll){ document.body.style.overflow=''; if(ultimoFoco) ultimoFoco.focus(); }
  }

  function abrirWidget(btn){
    var pid  = btn.getAttribute('data-pid');
    var nome = btn.getAttribute('data-nome');
    var foto = btn.getAttribute('data-foto');
    var link = btn.getAttribute('data-link');

    modal.hidden = true;                          // esconde a lista
    document.getElementById('uvr-wimg').src = foto;
    document.getElementById('uvr-wnome').textContent = nome;
    wmodal.hidden = false; wmodal.setAttribute('aria-hidden','false');
    document.body.style.overflow = 'hidden';

    // sem o web component disponível, cai para a página do produto
    if(!window.customElements || !customElements.get('univer-reviews')){
      setTimeout(function(){
        if(!customElements.get('univer-reviews')){ window.location.href = link; }
        else { montar(pid, link); }
      }, 1200);
      wbody.innerHTML = '<div class="uvr-loading"><div class="uvr-spin"></div><?php echo esc_js( __( 'Abrindo avaliação…', 'univer-reviews' ) ); ?></div>';
      return;
    }
    montar(pid, link);
  }

  function montar(pid, link){
    wbody.innerHTML = '<div class="uvr-loading"><div class="uvr-spin"></div><?php echo esc_js( __( 'Carregando…', 'univer-reviews' ) ); ?></div>';
    var el = document.createElement('univer-reviews');
    Object.keys(CFG).forEach(function(k){ if(CFG[k] !== '') el.setAttribute(k, CFG[k]); });
    el.setAttribute('product-id', pid);
    wbody.innerHTML = '';
    wbody.appendChild(el);
    abrirFormulario(el, link);
  }

  /* O widget não expõe API para abrir o formulário; o Shadow DOM é aberto,
     então localizamos o botão interno e clicamos. Se não aparecer, o cliente
     simplesmente clica nele — nada quebra. */
  function abrirFormulario(el, link){
    var tentativas = 0;
    var t = setInterval(function(){
      tentativas++;
      var sr = el.shadowRoot;
      if(sr){
        var b = [].slice.call(sr.querySelectorAll('button')).filter(function(x){
          return /escrever|coment|avali/i.test(x.textContent || '');
        })[0];
        if(b){ b.click(); clearInterval(t); return; }
      }
      if(tentativas > 30){ clearInterval(t); }   // ~7s: deixa como está
    }, 230);
  }
})();
</script>
		<?php
	}
}
