<?php
/**
 * Migrar avaliações: move todas as avaliações de um produto para outro.
 *
 * As avaliações vivem na plataforma UniverReviews; aqui elas trocam de
 * produto lá (PATCH /api/v1/reviews/:id com o product_id do destino) e os
 * comentários do WooCommerce ligados a elas (_univer_review_id) vão junto,
 * para a nota e a contagem do Woo acompanharem. Roda em lotes via AJAX para
 * não estourar o tempo de uma requisição em produtos com centenas de
 * avaliações, e cada migração fica no histórico com os ids movidos, o que
 * permite desfazer exatamente o que foi feito.
 *
 * @package UniverReviews
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Univer_Migrar {

    private const PAGE        = 'univer-reviews-migrar';
    private const NONCE       = 'univer_migrar';
    private const OPT_HIST    = 'univer_migracoes';
    private const HIST_MAX    = 20;
    private const LOTE        = 20;
    private const MAPA_CACHE  = 'univer_mig_mapa_produtos';

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'menu' ], 20 );
        add_action( 'wp_ajax_univer_migrar_preview', [ $this, 'ajax_preview' ] );
        add_action( 'wp_ajax_univer_migrar_lote', [ $this, 'ajax_lote' ] );
        add_action( 'wp_ajax_univer_migrar_desfazer', [ $this, 'ajax_desfazer' ] );
    }

    public function menu(): void {
        add_submenu_page(
            'univer-reviews',
            __( 'Migrar avaliações', 'univer-reviews' ),
            __( 'Migrar avaliações', 'univer-reviews' ),
            'manage_options',
            self::PAGE,
            [ $this, 'page' ]
        );
    }

    // ─── Página ──────────────────────────────────────────────────────────────

    public function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $historico = array_slice( (array) get_option( self::OPT_HIST, [] ), 0, self::HIST_MAX );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Migrar avaliações', 'univer-reviews' ); ?></h1>
            <p class="description" style="max-width:760px;">
                <?php esc_html_e( 'Move todas as avaliações de um produto para outro, na plataforma UniverReviews e nos comentários do WooCommerce. Útil quando um produto foi recriado ou trocou de página. As avaliações que o destino já tem continuam lá; as do produto de origem se juntam a elas.', 'univer-reviews' ); ?>
            </p>

            <div class="univer-section-card" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:760px;">
                <datalist id="univer-mig-produtos">
                    <?php foreach ( $this->produtos_woo() as $id => $titulo ) : ?>
                        <option value="<?php echo esc_attr( (string) $id ); ?>"><?php echo esc_html( $titulo ); ?></option>
                    <?php endforeach; ?>
                </datalist>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="univer-mig-origem"><?php esc_html_e( 'Produto de origem', 'univer-reviews' ); ?></label></th>
                        <td>
                            <input type="text" id="univer-mig-origem" list="univer-mig-produtos" class="regular-text" placeholder="<?php esc_attr_e( 'ID ou nome do produto que tem as avaliações', 'univer-reviews' ); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="univer-mig-destino"><?php esc_html_e( 'Produto de destino', 'univer-reviews' ); ?></label></th>
                        <td>
                            <input type="text" id="univer-mig-destino" list="univer-mig-produtos" class="regular-text" placeholder="<?php esc_attr_e( 'ID ou nome do produto que vai receber', 'univer-reviews' ); ?>">
                            <p class="description"><?php esc_html_e( 'Digite o ID ou comece pelo nome e escolha na lista.', 'univer-reviews' ); ?></p>
                        </td>
                    </tr>
                </table>
                <p>
                    <button type="button" class="button" id="univer-mig-preview"><?php esc_html_e( 'Ver o que vai mudar', 'univer-reviews' ); ?></button>
                </p>
                <div id="univer-mig-resumo" style="display:none;margin-top:12px;padding:14px 16px;background:#f6f7f7;border-radius:6px;"></div>
                <p id="univer-mig-acoes" style="display:none;margin-top:12px;">
                    <label style="display:block;margin-bottom:10px;">
                        <input type="checkbox" id="univer-mig-confirma">
                        <span id="univer-mig-confirma-texto"></span>
                    </label>
                    <button type="button" class="button button-primary" id="univer-mig-rodar" disabled></button>
                </p>
                <div id="univer-mig-progresso" style="display:none;margin-top:12px;">
                    <div style="background:#e5e5e5;border-radius:4px;height:10px;overflow:hidden;max-width:520px;">
                        <div id="univer-mig-barra" style="background:#2271b1;height:10px;width:0;transition:width .2s;"></div>
                    </div>
                    <p id="univer-mig-status" style="margin:8px 0 0;"></p>
                </div>
            </div>

            <h2><?php esc_html_e( 'Histórico', 'univer-reviews' ); ?></h2>
            <?php if ( empty( $historico ) ) : ?>
                <p class="description"><?php esc_html_e( 'Nenhuma migração feita ainda.', 'univer-reviews' ); ?></p>
            <?php else : ?>
                <table class="widefat striped" style="max-width:960px;">
                    <thead><tr>
                        <th><?php esc_html_e( 'Quando', 'univer-reviews' ); ?></th>
                        <th><?php esc_html_e( 'De', 'univer-reviews' ); ?></th>
                        <th><?php esc_html_e( 'Para', 'univer-reviews' ); ?></th>
                        <th><?php esc_html_e( 'Movidas', 'univer-reviews' ); ?></th>
                        <th><?php esc_html_e( 'Por', 'univer-reviews' ); ?></th>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ( $historico as $m ) : ?>
                        <tr>
                            <td><?php echo esc_html( wp_date( 'd/m/Y H:i', (int) $m['em'] ) ); ?></td>
                            <td><?php echo esc_html( $this->rotulo_produto( (int) $m['origem_wc'] ) ); ?></td>
                            <td><?php echo esc_html( $this->rotulo_produto( (int) $m['destino_wc'] ) ); ?></td>
                            <td><?php echo esc_html( (string) count( (array) $m['ids'] ) ); ?><?php echo ! empty( $m['falhas'] ) ? esc_html( sprintf( ' (%d falharam)', (int) $m['falhas'] ) ) : ''; ?></td>
                            <td><?php echo esc_html( (string) ( $m['usuario'] ?? '' ) ); ?></td>
                            <td>
                                <?php if ( ! empty( $m['desfeita'] ) ) : ?>
                                    <em><?php esc_html_e( 'Desfeita', 'univer-reviews' ); ?></em>
                                <?php elseif ( ! empty( $m['ids'] ) ) : ?>
                                    <button type="button" class="button button-small univer-mig-desfazer" data-id="<?php echo esc_attr( (string) $m['id'] ); ?>" data-total="<?php echo esc_attr( (string) count( (array) $m['ids'] ) ); ?>"><?php esc_html_e( 'Desfazer', 'univer-reviews' ); ?></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
        $this->script();
    }

    private function script(): void {
        $cfg = [
            'ajax'  => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( self::NONCE ),
        ];
        ?>
        <script>
        (function(){
            var cfg = <?php echo wp_json_encode( $cfg ); ?>;
            var $ = function(id){ return document.getElementById(id); };
            var plano = null;

            function post(action, data){
                var body = new URLSearchParams(Object.assign({ action: action, nonce: cfg.nonce }, data || {}));
                return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function(r){ return r.json(); })
                    .then(function(j){ if (!j.success) { throw new Error((j.data && j.data.message) || 'Erro'); } return j.data; });
            }
            function idDe(input){
                var v = (input.value || '').trim();
                var m = v.match(/^\d+/);
                if (m) return m[0];
                var opts = document.querySelectorAll('#univer-mig-produtos option');
                for (var i = 0; i < opts.length; i++) { if (opts[i].textContent.trim() === v) return opts[i].value; }
                return v;
            }
            function progresso(feitas, total, texto){
                $('univer-mig-progresso').style.display = 'block';
                $('univer-mig-barra').style.width = (total ? Math.min(100, Math.round(feitas / total * 100)) : 100) + '%';
                $('univer-mig-status').textContent = texto;
            }
            function esc(s){ var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

            $('univer-mig-preview').addEventListener('click', function(){
                var btn = this;
                plano = null;
                $('univer-mig-acoes').style.display = 'none';
                $('univer-mig-progresso').style.display = 'none';
                $('univer-mig-resumo').style.display = 'block';
                $('univer-mig-resumo').textContent = 'Consultando…';
                btn.disabled = true;
                post('univer_migrar_preview', { origem: idDe($('univer-mig-origem')), destino: idDe($('univer-mig-destino')) })
                    .then(function(d){
                        plano = d;
                        var html = '<strong>De:</strong> ' + esc(d.origem.titulo) + ' (#' + d.origem.id + ') — ' + d.origem.avaliacoes + ' avaliações<br>'
                                 + '<strong>Para:</strong> ' + esc(d.destino.titulo) + ' (#' + d.destino.id + ') — ' + d.destino.avaliacoes + ' avaliações hoje';
                        if (d.destino.criar) html += '<br><em>O destino ainda não existe na UniverReviews e será criado ao migrar.</em>';
                        if (d.origem.avaliacoes === 0) html += '<br><strong>Não há avaliações para mover.</strong>';
                        $('univer-mig-resumo').innerHTML = html;
                        if (d.origem.avaliacoes > 0) {
                            $('univer-mig-confirma').checked = false;
                            $('univer-mig-confirma-texto').textContent = 'Entendi: as ' + d.origem.avaliacoes + ' avaliações saem de "' + d.origem.titulo + '" e passam a aparecer em "' + d.destino.titulo + '".';
                            $('univer-mig-rodar').textContent = 'Migrar ' + d.origem.avaliacoes + ' avaliações';
                            $('univer-mig-rodar').disabled = true;
                            $('univer-mig-acoes').style.display = 'block';
                        }
                    })
                    .catch(function(e){ $('univer-mig-resumo').textContent = e.message; })
                    .then(function(){ btn.disabled = false; });
            });

            $('univer-mig-confirma').addEventListener('change', function(){ $('univer-mig-rodar').disabled = !this.checked; });

            $('univer-mig-rodar').addEventListener('click', function(){
                if (!plano) return;
                var btn = this, total = plano.origem.avaliacoes, movidas = 0, falhas = 0;
                btn.disabled = true; $('univer-mig-preview').disabled = true;
                progresso(0, total, 'Migrando…');
                (function lote(){
                    post('univer_migrar_lote', { plano: plano.token })
                        .then(function(d){
                            movidas += d.movidas; falhas += d.falhas;
                            progresso(movidas, total, movidas + ' de ' + total + ' migradas' + (falhas ? ' · ' + falhas + ' falharam' : ''));
                            if (d.terminou) {
                                progresso(total, total, 'Pronto: ' + movidas + ' avaliações migradas' + (falhas ? ', ' + falhas + ' falharam (veja o log do PHP)' : '') + '. O cache das duas páginas foi limpo.');
                                setTimeout(function(){ location.reload(); }, 2500);
                            } else { lote(); }
                        })
                        .catch(function(e){ progresso(movidas, total, 'Parou: ' + e.message + ' — ' + movidas + ' migradas até aqui. Pode rodar de novo.'); $('univer-mig-preview').disabled = false; });
                })();
            });

            document.querySelectorAll('.univer-mig-desfazer').forEach(function(b){
                b.addEventListener('click', function(){
                    var btn = this, id = btn.dataset.id, total = +btn.dataset.total, voltaram = 0;
                    if (btn.dataset.armado !== '1') { btn.dataset.armado = '1'; btn.textContent = 'Confirmar desfazer'; return; }
                    btn.disabled = true;
                    (function lote(){
                        post('univer_migrar_desfazer', { migracao: id })
                            .then(function(d){
                                voltaram += d.movidas;
                                btn.textContent = voltaram + ' de ' + total + '…';
                                if (d.terminou) { btn.textContent = 'Desfeita'; setTimeout(function(){ location.reload(); }, 1200); } else { lote(); }
                            })
                            .catch(function(e){ btn.textContent = 'Erro: ' + e.message; btn.disabled = false; btn.dataset.armado = ''; });
                    })();
                });
            });
        })();
        </script>
        <?php
    }

    // ─── AJAX ────────────────────────────────────────────────────────────────

    public function ajax_preview(): void {
        $this->autorizar();

        $origem_wc  = absint( $_POST['origem'] ?? 0 );
        $destino_wc = absint( $_POST['destino'] ?? 0 );
        if ( ! $origem_wc || ! $destino_wc ) {
            wp_send_json_error( [ 'message' => __( 'Escolha os dois produtos.', 'univer-reviews' ) ] );
        }
        if ( $origem_wc === $destino_wc ) {
            wp_send_json_error( [ 'message' => __( 'Origem e destino são o mesmo produto.', 'univer-reviews' ) ] );
        }
        foreach ( [ $origem_wc, $destino_wc ] as $id ) {
            if ( 'product' !== get_post_type( $id ) ) {
                /* translators: %d: post id */
                wp_send_json_error( [ 'message' => sprintf( __( 'O ID %d não é um produto do WooCommerce.', 'univer-reviews' ), $id ) ] );
            }
        }

        $mapa = $this->mapa_produtos( true );
        if ( is_wp_error( $mapa ) ) {
            wp_send_json_error( [ 'message' => $mapa->get_error_message() ] );
        }

        $origem_saas = $mapa[ (string) $origem_wc ] ?? null;
        if ( ! $origem_saas ) {
            wp_send_json_error( [ 'message' => __( 'O produto de origem não existe na UniverReviews, então não tem avaliações lá para mover.', 'univer-reviews' ) ] );
        }
        $destino_saas = $mapa[ (string) $destino_wc ] ?? null;

        $n_origem  = $this->contar( $origem_saas );
        $n_destino = $destino_saas ? $this->contar( $destino_saas ) : 0;
        if ( is_wp_error( $n_origem ) || is_wp_error( $n_destino ) ) {
            wp_send_json_error( [ 'message' => __( 'Não consegui contar as avaliações na UniverReviews.', 'univer-reviews' ) ] );
        }

        $token = wp_generate_password( 20, false );
        set_transient( 'univer_mig_plano_' . $token, [
            'origem_wc'    => $origem_wc,
            'destino_wc'   => $destino_wc,
            'origem_saas'  => $origem_saas,
            'destino_saas' => $destino_saas,
            'historico'    => '',
            'usuario'      => get_current_user_id(),
        ], 2 * HOUR_IN_SECONDS );

        wp_send_json_success( [
            'token'   => $token,
            'origem'  => [ 'id' => $origem_wc, 'titulo' => get_the_title( $origem_wc ), 'avaliacoes' => (int) $n_origem ],
            'destino' => [ 'id' => $destino_wc, 'titulo' => get_the_title( $destino_wc ), 'avaliacoes' => (int) $n_destino, 'criar' => ! $destino_saas ],
        ] );
    }

    public function ajax_lote(): void {
        $this->autorizar();

        $token = sanitize_key( (string) ( $_POST['plano'] ?? '' ) );
        $plano = $token ? get_transient( 'univer_mig_plano_' . $token ) : false;
        if ( ! is_array( $plano ) || (int) $plano['usuario'] !== get_current_user_id() ) {
            wp_send_json_error( [ 'message' => __( 'A pré-visualização expirou. Clique em "Ver o que vai mudar" de novo.', 'univer-reviews' ) ] );
        }

        if ( empty( $plano['destino_saas'] ) ) {
            $criado = $this->criar_produto_saas( (int) $plano['destino_wc'], (string) $plano['origem_saas'] );
            if ( is_wp_error( $criado ) ) {
                wp_send_json_error( [ 'message' => $criado->get_error_message() ] );
            }
            $plano['destino_saas'] = $criado;
        }

        if ( '' === $plano['historico'] ) {
            $plano['historico'] = $this->abrir_historico( $plano );
        }

        // Sempre a página 1: o que já foi movido sai do filtro da origem.
        // Falhas de um lote voltariam nessa mesma página, então pulamos elas
        // pelo offset guardado no plano em vez de tentar de novo para sempre.
        $pular  = (int) ( $plano['pular'] ?? 0 );
        $pagina = $this->listar( (string) $plano['origem_saas'], self::LOTE + $pular );
        if ( is_wp_error( $pagina ) ) {
            wp_send_json_error( [ 'message' => $pagina->get_error_message() ] );
        }
        $ids = array_slice( $pagina, $pular, self::LOTE );

        [ $movidas, $falhas ] = $this->mover( $ids, (string) $plano['destino_saas'], (int) $plano['destino_wc'] );
        $this->registrar( (string) $plano['historico'], $movidas, count( $falhas ) );

        $plano['pular'] = $pular + count( $falhas );
        $terminou       = count( $ids ) < self::LOTE;

        if ( $terminou ) {
            delete_transient( 'univer_mig_plano_' . $token );
            $this->depois( [ (int) $plano['origem_wc'], (int) $plano['destino_wc'] ] );
        } else {
            set_transient( 'univer_mig_plano_' . $token, $plano, 2 * HOUR_IN_SECONDS );
        }

        wp_send_json_success( [ 'movidas' => count( $movidas ), 'falhas' => count( $falhas ), 'terminou' => $terminou ] );
    }

    public function ajax_desfazer(): void {
        $this->autorizar();

        $id   = sanitize_key( (string) ( $_POST['migracao'] ?? '' ) );
        $hist = (array) get_option( self::OPT_HIST, [] );
        $idx  = null;
        foreach ( $hist as $i => $m ) {
            if ( ( $m['id'] ?? '' ) === $id ) {
                $idx = $i;
                break;
            }
        }
        if ( null === $idx || ! empty( $hist[ $idx ]['desfeita'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Migração não encontrada ou já desfeita.', 'univer-reviews' ) ] );
        }

        $m      = $hist[ $idx ];
        $feitos = (int) ( $m['desfeitos'] ?? 0 );
        $ids    = array_slice( (array) $m['ids'], $feitos, self::LOTE );

        [ $movidas, $falhas ] = $this->mover( $ids, (string) $m['origem_saas'], (int) $m['origem_wc'] );

        $hist                       = (array) get_option( self::OPT_HIST, [] );
        $hist[ $idx ]['desfeitos'] = $feitos + count( $ids );
        $terminou                   = $hist[ $idx ]['desfeitos'] >= count( (array) $m['ids'] );
        if ( $terminou ) {
            $hist[ $idx ]['desfeita'] = time();
        }
        update_option( self::OPT_HIST, $hist, false );

        if ( $falhas ) {
            $this->log( 'desfazer', [ 'migracao' => $id, 'falhas' => $falhas ] );
        }
        if ( $terminou ) {
            $this->depois( [ (int) $m['origem_wc'], (int) $m['destino_wc'] ] );
        }

        wp_send_json_success( [ 'movidas' => count( $movidas ), 'falhas' => count( $falhas ), 'terminou' => $terminou ] );
    }

    // ─── Núcleo ──────────────────────────────────────────────────────────────

    /**
     * Move as avaliações (ids da UniverReviews) para o produto da plataforma
     * e leva junto o comentário do WooCommerce ligado a cada uma.
     *
     * @return array{0: string[], 1: array<string, string>} [movidas, falhas id => motivo]
     */
    private function mover( array $ids, string $produto_saas, int $produto_wc ): array {
        $movidas = [];
        $falhas  = [];
        foreach ( $ids as $review_id ) {
            $r = $this->api( '/api/v1/reviews/' . rawurlencode( (string) $review_id ), 'PATCH', [ 'review' => [ 'product_id' => $produto_saas ] ] );
            if ( is_wp_error( $r ) ) {
                $falhas[ $review_id ] = $r->get_error_message();
                continue;
            }
            $movidas[] = (string) $review_id;
            $this->mover_comentario( (string) $review_id, $produto_wc );
        }
        if ( $falhas ) {
            $this->log( 'mover', [ 'destino' => $produto_saas, 'falhas' => $falhas ] );
        }
        return [ $movidas, $falhas ];
    }

    private function mover_comentario( string $review_id, int $produto_wc ): void {
        global $wpdb;
        $comment_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = '_univer_review_id' AND meta_value = %s LIMIT 1",
            $review_id
        ) );
        if ( ! $comment_id ) {
            return;
        }
        $antigo = (int) get_comment( $comment_id )->comment_post_ID;
        if ( $antigo === $produto_wc ) {
            return;
        }
        // Direto no banco: wp_update_comment dispararia o push para a
        // plataforma (sync_status_change) à toa — lá a avaliação já mudou.
        $wpdb->update( $wpdb->comments, [ 'comment_post_ID' => $produto_wc ], [ 'comment_ID' => $comment_id ] );
        $wpdb->update( $wpdb->comments, [ 'comment_post_ID' => $produto_wc ], [ 'comment_parent' => $comment_id ] );
        clean_comment_cache( $comment_id );
        wp_update_comment_count( $antigo );
        wp_update_comment_count( $produto_wc );
    }

    /** Recalcula a nota do Woo e limpa os caches das páginas envolvidas. */
    private function depois( array $produtos_wc ): void {
        $workspace_id = (string) get_option( 'univer_workspace_id', '' );
        foreach ( array_unique( $produtos_wc ) as $id ) {
            if ( class_exists( 'WC_Comments' ) ) {
                WC_Comments::clear_transients( $id );
            }
            $ids = [ (string) $id ];
            if ( class_exists( 'Univer_Shortcode' ) && method_exists( 'Univer_Shortcode', 'resolve_product_id' ) ) {
                $ids[] = Univer_Shortcode::resolve_product_id( (string) $id );
            }
            foreach ( array_unique( $ids ) as $pid ) {
                delete_transient( 'univer_rating_' . md5( $workspace_id . ':' . $pid ) );
            }
            do_action( 'litespeed_purge_post', $id );
        }
    }

    private function criar_produto_saas( int $produto_wc, string $modelo_saas ) {
        $modelo = $this->api( '/api/v1/products/' . rawurlencode( $modelo_saas ) );
        $plataforma = is_array( $modelo ) ? (string) ( $modelo['data']['platform'] ?? 'woocommerce' ) : 'woocommerce';
        $produto    = function_exists( 'wc_get_product' ) ? wc_get_product( $produto_wc ) : null;
        $imagem     = get_the_post_thumbnail_url( $produto_wc, 'woocommerce_thumbnail' );

        $r = $this->api( '/api/v1/products', 'POST', [ 'product' => array_filter( [
            'platform'            => $plataforma,
            'platform_product_id' => (string) $produto_wc,
            'handle'              => (string) get_post_field( 'post_name', $produto_wc ),
            'title'               => get_the_title( $produto_wc ),
            'image_url'           => $imagem ?: null,
            'price'               => $produto ? (string) $produto->get_price() : null,
            'active'              => true,
        ], static fn( $v ) => null !== $v && '' !== $v ) ] );

        if ( is_wp_error( $r ) || empty( $r['data']['id'] ) ) {
            return new WP_Error( 'univer_mig_criar', __( 'Não consegui criar o produto de destino na UniverReviews.', 'univer-reviews' ) );
        }
        delete_transient( self::MAPA_CACHE );
        return (string) $r['data']['id'];
    }

    /** platform_product_id (id do Woo) → id do produto na UniverReviews. */
    private function mapa_produtos( bool $renovar = false ) {
        $mapa = $renovar ? false : get_transient( self::MAPA_CACHE );
        if ( is_array( $mapa ) ) {
            return $mapa;
        }
        $mapa   = [];
        $pagina = 1;
        do {
            $r = $this->api( '/api/v1/products?per_page=100&page=' . $pagina );
            if ( is_wp_error( $r ) ) {
                return $r;
            }
            foreach ( (array) ( $r['data'] ?? [] ) as $p ) {
                if ( ! empty( $p['platform_product_id'] ) && ! isset( $mapa[ (string) $p['platform_product_id'] ] ) ) {
                    $mapa[ (string) $p['platform_product_id'] ] = (string) $p['id'];
                }
            }
            $total = (int) ( $r['meta']['total_pages'] ?? 1 );
            $pagina++;
        } while ( $pagina <= $total && $pagina <= 50 );

        set_transient( self::MAPA_CACHE, $mapa, 10 * MINUTE_IN_SECONDS );
        return $mapa;
    }

    /** Total de avaliações do produto na plataforma, em qualquer status. */
    private function contar( string $produto_saas ) {
        $r = $this->api( '/api/v1/reviews?per_page=1&product_id=' . rawurlencode( $produto_saas ) );
        return is_wp_error( $r ) ? $r : (int) ( $r['meta']['total_count'] ?? 0 );
    }

    /** @return string[]|WP_Error ids das primeiras $limite avaliações (antigas primeiro). */
    private function listar( string $produto_saas, int $limite ) {
        $r = $this->api( '/api/v1/reviews?sort=created_at&dir=asc&per_page=' . min( 100, $limite ) . '&product_id=' . rawurlencode( $produto_saas ) );
        if ( is_wp_error( $r ) ) {
            return $r;
        }
        return array_values( array_filter( array_map( static fn( $x ) => (string) ( $x['id'] ?? '' ), (array) ( $r['data'] ?? [] ) ) ) );
    }

    private function abrir_historico( array $plano ): string {
        $id   = sanitize_key( wp_generate_password( 12, false ) );
        $user = wp_get_current_user();
        $hist = (array) get_option( self::OPT_HIST, [] );
        array_unshift( $hist, [
            'id'           => $id,
            'em'           => time(),
            'usuario'      => $user ? $user->display_name : '',
            'origem_wc'    => (int) $plano['origem_wc'],
            'destino_wc'   => (int) $plano['destino_wc'],
            'origem_saas'  => (string) $plano['origem_saas'],
            'destino_saas' => (string) $plano['destino_saas'],
            'ids'          => [],
            'falhas'       => 0,
        ] );
        update_option( self::OPT_HIST, array_slice( $hist, 0, self::HIST_MAX ), false );
        return $id;
    }

    private function registrar( string $historico, array $movidas, int $falhas ): void {
        $hist = (array) get_option( self::OPT_HIST, [] );
        foreach ( $hist as $i => $m ) {
            if ( ( $m['id'] ?? '' ) === $historico ) {
                $hist[ $i ]['ids']    = array_values( array_merge( (array) $m['ids'], $movidas ) );
                $hist[ $i ]['falhas'] = (int) $m['falhas'] + $falhas;
                update_option( self::OPT_HIST, $hist, false );
                return;
            }
        }
    }

    // ─── Infra ───────────────────────────────────────────────────────────────

    private function autorizar(): void {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'Sem permissão.', 'univer-reviews' ) ], 403 );
        }
    }

    /** @return array|WP_Error JSON decodificado ou erro com o status da API. */
    private function api( string $endpoint, string $method = 'GET', ?array $data = null ) {
        $key = (string) get_option( 'univer_api_key', '' );
        if ( '' === $key ) {
            return new WP_Error( 'univer_mig_config', __( 'Configure a API Key do UniverReviews antes de migrar.', 'univer-reviews' ) );
        }
        $args = [
            'method'  => $method,
            'timeout' => 20,
            'headers' => [
                'Authorization'   => 'Bearer ' . $key,
                'X-Plugin-Source' => 'wordpress/' . UNIVER_VERSION,
                'Content-Type'    => 'application/json',
                'Accept'          => 'application/json',
            ],
        ];
        if ( null !== $data ) {
            $args['body'] = wp_json_encode( $data );
        }
        $resp = wp_remote_request( rtrim( (string) get_option( 'univer_api_url', UNIVER_API_URL ), '/' ) . $endpoint, $args );
        if ( is_wp_error( $resp ) ) {
            return $resp;
        }
        $code = (int) wp_remote_retrieve_response_code( $resp );
        $json = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
        if ( $code < 200 || $code >= 300 ) {
            $msg = 403 === $code
                ? __( 'A API Key não tem permissão de escrita (scope "write").', 'univer-reviews' )
                : sprintf( 'HTTP %d %s', $code, is_array( $json ) ? (string) ( $json['error'] ?? '' ) : '' );
            return new WP_Error( 'univer_mig_http', trim( $msg ) );
        }
        return is_array( $json ) ? $json : [];
    }

    /** @return array<int, string> id => "id — título" dos produtos publicados ou rascunho. */
    private function produtos_woo(): array {
        $ids = get_posts( [
            'post_type'      => 'product',
            'post_status'    => [ 'publish', 'draft', 'private', 'pending' ],
            'posts_per_page' => 2000,
            'fields'         => 'ids',
            'orderby'        => 'title',
            'order'          => 'ASC',
        ] );
        $out = [];
        foreach ( $ids as $id ) {
            $out[ (int) $id ] = $this->rotulo_produto( (int) $id );
        }
        return $out;
    }

    private function rotulo_produto( int $id ): string {
        $titulo = get_the_title( $id );
        $status = get_post_status( $id );
        return sprintf( '%d — %s%s', $id, $titulo ?: '(sem título)', $status && 'publish' !== $status ? ' [' . $status . ']' : '' );
    }

    private function log( string $contexto, array $dados ): void {
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            error_log( '[UniverReviews migrar] ' . $contexto . ' ' . wp_json_encode( $dados ) ); // phpcs:ignore
        }
    }
}
