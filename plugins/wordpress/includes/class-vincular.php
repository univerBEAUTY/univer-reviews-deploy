<?php
/**
 * Vincular avaliações: um produto passa a mostrar as avaliações (e,
 * opcionalmente, os vídeos) de outro, sem copiar nem mover nada.
 *
 * O vínculo é a meta `_ukit_avaliacoes_de` no produto de destino, a mesma
 * chave do Univer Kits — com ele ativo, é o Univer Kits que troca o id no
 * filtro `univer_reviews_product_id` e copia nota/contagem para o Woo todo
 * dia; sem ele, esta classe faz as duas coisas. Os vídeos (Univer Shoppable
 * Videos) ganham linhas em `lsv_video_products`, e as que este módulo criou
 * ficam em `_univer_vinculo_videos` para o "Desvincular" tirar só elas.
 *
 * @package UniverReviews
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Univer_Vincular {

    public const META        = '_ukit_avaliacoes_de';
    public const META_VIDEOS = '_univer_vinculo_videos';
    private const PAGE       = 'univer-reviews-vincular';
    private const NONCE      = 'univer_vincular';
    private const CRON       = 'univer_vinculos_nota';

    public function __construct() {
        // Sem o Univer Kits, o vínculo precisa de alguém para trocar o id e
        // manter a nota do Woo em dia.
        add_action( 'plugins_loaded', function (): void {
            if ( class_exists( 'Univer_Kits' ) ) {
                return;
            }
            add_filter( 'univer_reviews_product_id', [ self::class, 'id_das_avaliacoes' ], 5 );
            add_action( self::CRON, [ self::class, 'copiar_notas' ] );
            if ( ! wp_next_scheduled( self::CRON ) ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
            }
        }, 30 );

        if ( is_admin() ) {
            add_action( 'admin_menu', [ $this, 'menu' ], 20 );
            add_action( 'admin_post_univer_vincular', [ $this, 'salvar' ] );
            add_action( 'admin_post_univer_desvincular', [ $this, 'desfazer' ] );
        }
    }

    public static function origem( int $id ): int {
        $o = (int) get_post_meta( $id, self::META, true );
        return ( $o > 0 && $o !== $id && 'product' === get_post_type( $o ) ) ? $o : 0;
    }

    public static function id_das_avaliacoes( $id ) {
        $o = self::origem( (int) $id );
        return $o ? (string) $o : $id;
    }

    /** Cron diário: a origem ganha avaliação nova, o destino acompanha. */
    public static function copiar_notas(): void {
        foreach ( self::vinculos() as $destino => $origem ) {
            self::copiar_nota( $destino, $origem );
        }
    }

    // ─── Página ──────────────────────────────────────────────────────────────

    public function menu(): void {
        add_submenu_page(
            'univer-reviews',
            __( 'Vincular avaliações', 'univer-reviews' ),
            __( 'Vincular avaliações', 'univer-reviews' ),
            'manage_options',
            self::PAGE,
            [ $this, 'page' ]
        );
    }

    public function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $tem_videos = self::tem_videos();
        $vinculos   = self::vinculos();
        $msg        = sanitize_key( (string) ( $_GET['univer_msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
        $mensagens  = [
            'ok'         => [ 'success', __( 'Vínculo salvo. A página do produto já mostra as avaliações da origem.', 'univer-reviews' ) ],
            'removido'   => [ 'success', __( 'Vínculo removido. O produto voltou a mostrar só as avaliações dele.', 'univer-reviews' ) ],
            'mesmo'      => [ 'error', __( 'Origem e destino são o mesmo produto.', 'univer-reviews' ) ],
            'invalido'   => [ 'error', __( 'Escolha dois produtos do WooCommerce.', 'univer-reviews' ) ],
            'e_origem'   => [ 'error', __( 'O destino já empresta avaliações para outro produto. Desvincule aquele primeiro.', 'univer-reviews' ) ],
        ];
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Vincular avaliações', 'univer-reviews' ); ?></h1>
            <?php if ( isset( $mensagens[ $msg ] ) ) : ?>
                <div class="notice notice-<?php echo esc_attr( $mensagens[ $msg ][0] ); ?> is-dismissible"><p><?php echo esc_html( $mensagens[ $msg ][1] ); ?></p></div>
            <?php endif; ?>
            <p class="description" style="max-width:760px;">
                <?php esc_html_e( 'O produto de destino passa a mostrar as avaliações, as perguntas e a nota do produto de origem. Nada é copiado nem tirado da origem: avaliações novas da origem aparecem no destino sozinhas, e desvincular volta tudo como era.', 'univer-reviews' ); ?>
            </p>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="univer-section-card" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px 24px;margin:16px 0;max-width:760px;">
                <input type="hidden" name="action" value="univer_vincular">
                <?php wp_nonce_field( self::NONCE ); ?>
                <datalist id="univer-vinc-produtos">
                    <?php foreach ( $this->produtos_woo() as $id => $rotulo ) : ?>
                        <option value="<?php echo esc_attr( (string) $id ); ?>"><?php echo esc_html( $rotulo ); ?></option>
                    <?php endforeach; ?>
                </datalist>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="univer-vinc-origem"><?php esc_html_e( 'Mostrar as avaliações de', 'univer-reviews' ); ?></label></th>
                        <td><input type="text" id="univer-vinc-origem" name="origem" list="univer-vinc-produtos" class="regular-text" required placeholder="<?php esc_attr_e( 'ID ou nome do produto que tem as avaliações', 'univer-reviews' ); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="univer-vinc-destino"><?php esc_html_e( 'No produto', 'univer-reviews' ); ?></label></th>
                        <td>
                            <input type="text" id="univer-vinc-destino" name="destino" list="univer-vinc-produtos" class="regular-text" required placeholder="<?php esc_attr_e( 'ID ou nome do produto que vai exibir', 'univer-reviews' ); ?>">
                            <p class="description"><?php esc_html_e( 'Digite o ID ou comece pelo nome e escolha na lista.', 'univer-reviews' ); ?></p>
                        </td>
                    </tr>
                    <?php if ( $tem_videos ) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Vídeos', 'univer-reviews' ); ?></th>
                        <td>
                            <label><input type="checkbox" name="videos" value="1" checked> <?php esc_html_e( 'Também mostrar os vídeos da origem (Univer Shoppable Videos)', 'univer-reviews' ); ?></label>
                        </td>
                    </tr>
                    <?php endif; ?>
                </table>
                <?php submit_button( __( 'Vincular', 'univer-reviews' ), 'primary', 'submit', false ); ?>
            </form>

            <h2><?php esc_html_e( 'Vínculos ativos', 'univer-reviews' ); ?></h2>
            <?php if ( empty( $vinculos ) ) : ?>
                <p class="description"><?php esc_html_e( 'Nenhum produto mostra avaliações de outro.', 'univer-reviews' ); ?></p>
            <?php else : ?>
                <table class="widefat striped" style="max-width:960px;">
                    <thead><tr>
                        <th><?php esc_html_e( 'Produto', 'univer-reviews' ); ?></th>
                        <th><?php esc_html_e( 'Mostra as avaliações de', 'univer-reviews' ); ?></th>
                        <th><?php esc_html_e( 'Avaliações', 'univer-reviews' ); ?></th>
                        <?php if ( $tem_videos ) : ?><th><?php esc_html_e( 'Vídeos vinculados aqui', 'univer-reviews' ); ?></th><?php endif; ?>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ( $vinculos as $destino => $origem ) : ?>
                        <tr>
                            <td><a href="<?php echo esc_url( (string) get_permalink( $destino ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $this->rotulo( $destino ) ); ?></a></td>
                            <td><a href="<?php echo esc_url( (string) get_permalink( $origem ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $this->rotulo( $origem ) ); ?></a></td>
                            <td><?php echo esc_html( $this->total_avaliacoes( $origem ) ); ?></td>
                            <?php if ( $tem_videos ) : ?><td><?php echo esc_html( (string) count( self::videos_vinculados( $destino ) ) ); ?></td><?php endif; ?>
                            <td>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0;">
                                    <input type="hidden" name="action" value="univer_desvincular">
                                    <input type="hidden" name="destino" value="<?php echo esc_attr( (string) $destino ); ?>">
                                    <?php wp_nonce_field( self::NONCE ); ?>
                                    <button type="submit" class="button button-small"><?php esc_html_e( 'Desvincular', 'univer-reviews' ); ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    // ─── Ações ───────────────────────────────────────────────────────────────

    public function salvar(): void {
        $this->autorizar();

        $origem  = absint( $_POST['origem'] ?? 0 );
        $destino = absint( $_POST['destino'] ?? 0 );
        if ( ! $origem || ! $destino || 'product' !== get_post_type( $origem ) || 'product' !== get_post_type( $destino ) ) {
            $this->voltar( 'invalido' );
        }
        if ( $origem === $destino ) {
            $this->voltar( 'mesmo' );
        }
        // O filtro troca o id um passo só: se a origem já mostra as de
        // outro, aponta direto para lá em vez de mostrar uma lista vazia.
        $origem = self::origem( $origem ) ?: $origem;
        if ( $origem === $destino ) {
            $this->voltar( 'mesmo' );
        }
        if ( in_array( $destino, self::vinculos(), true ) ) {
            $this->voltar( 'e_origem' );
        }

        update_post_meta( $destino, self::META, $origem );
        if ( ! empty( $_POST['videos'] ) && self::tem_videos() ) {
            self::vincular_videos( $origem, $destino );
        }
        self::copiar_nota( $destino, $origem );
        self::limpar_caches( $destino );

        $this->voltar( 'ok' );
    }

    public function desfazer(): void {
        $this->autorizar();

        $destino = absint( $_POST['destino'] ?? 0 );
        if ( ! $destino ) {
            $this->voltar( 'invalido' );
        }

        delete_post_meta( $destino, self::META );
        if ( self::tem_videos() ) {
            self::desvincular_videos( $destino );
        }
        // Nota e contagem voltam a ser as dos comentários do próprio produto.
        if ( class_exists( 'WC_Comments' ) ) {
            WC_Comments::clear_transients( $destino );
        }
        self::limpar_caches( $destino );

        $this->voltar( 'removido' );
    }

    // ─── Núcleo ──────────────────────────────────────────────────────────────

    /** @return array<int, int> destino => origem */
    public static function vinculos(): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value > 0",
            self::META
        ) );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $destino = (int) $r->post_id;
            $origem  = self::origem( $destino );
            if ( $origem ) {
                $out[ $destino ] = $origem;
            }
        }
        return $out;
    }

    /** Copia nota, contagem e distribuição da origem para o destino. */
    private static function copiar_nota( int $destino, int $origem ): void {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return;
        }
        $de   = wc_get_product( $origem );
        $para = wc_get_product( $destino );
        if ( ! $de || ! $para ) {
            return;
        }
        $para->set_average_rating( $de->get_average_rating( 'edit' ) );
        $para->set_review_count( $de->get_review_count( 'edit' ) );
        $para->set_rating_counts( $de->get_rating_counts( 'edit' ) );
        $para->save();
    }

    private static function tem_videos(): bool {
        global $wpdb;
        $tabela = $wpdb->prefix . 'lsv_video_products';
        return $tabela === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tabela ) );
    }

    /** Liga ao destino os vídeos da origem que ele ainda não tem. */
    private static function vincular_videos( int $origem, int $destino ): void {
        global $wpdb;
        $tabela = $wpdb->prefix . 'lsv_video_products';
        $da_origem = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT video_id FROM {$tabela} WHERE product_id = %d", $origem ) ) );
        $ja_tem    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT video_id FROM {$tabela} WHERE product_id = %d", $destino ) ) );
        $novos     = array_values( array_diff( $da_origem, $ja_tem ) );
        foreach ( $novos as $video ) {
            $wpdb->insert( $tabela, [ 'video_id' => $video, 'product_id' => $destino ], [ '%d', '%d' ] );
        }
        update_post_meta( $destino, self::META_VIDEOS, array_values( array_unique( array_merge( self::videos_vinculados( $destino ), $novos ) ) ) );
        delete_transient( 'lsv_product_videos_' . $destino );
    }

    private static function desvincular_videos( int $destino ): void {
        global $wpdb;
        foreach ( self::videos_vinculados( $destino ) as $video ) {
            $wpdb->delete( $wpdb->prefix . 'lsv_video_products', [ 'video_id' => $video, 'product_id' => $destino ], [ '%d', '%d' ] );
        }
        delete_post_meta( $destino, self::META_VIDEOS );
        delete_transient( 'lsv_product_videos_' . $destino );
    }

    /** @return int[] vídeos que este módulo ligou ao produto. */
    private static function videos_vinculados( int $destino ): array {
        $v = get_post_meta( $destino, self::META_VIDEOS, true );
        return is_array( $v ) ? array_map( 'intval', $v ) : [];
    }

    /**
     * Resumo do UniverReviews, LiteSpeed e — quando o LiteSpeed está ligado
     * ao Cloudflare (APO) — a URL do produto no Cloudflare. Sem isso o
     * visitante continua vendo a página antiga por horas.
     */
    private static function limpar_caches( int $destino ): void {
        $workspace_id = (string) get_option( 'univer_workspace_id', '' );
        delete_transient( 'univer_rating_' . md5( $workspace_id . ':' . $destino ) );
        $origem = self::origem( $destino );
        if ( $origem ) {
            delete_transient( 'univer_rating_' . md5( $workspace_id . ':' . $origem ) );
        }

        do_action( 'litespeed_purge_post', $destino );

        $url = get_permalink( $destino );
        if ( ! $url || ! class_exists( '\LiteSpeed\CDN\Cloudflare' ) ) {
            return;
        }
        try {
            $cf   = \LiteSpeed\CDN\Cloudflare::cls();
            $ref  = new ReflectionClass( $cf );
            if ( ! $ref->hasMethod( 'zone' ) || ! $ref->hasMethod( 'cloudflare_call' ) ) {
                return;
            }
            $zone = $ref->getMethod( 'zone' );
            $zone->setAccessible( true );
            $id = $zone->invoke( $cf );
            if ( ! $id ) {
                return;
            }
            $call = $ref->getMethod( 'cloudflare_call' );
            $call->setAccessible( true );
            $call->invoke( $cf, 'https://api.cloudflare.com/client/v4/zones/' . $id . '/purge_cache', 'DELETE', [ 'files' => [ $url ] ] );
        } catch ( \Throwable $e ) {
            // Cache do Cloudflare expira sozinho; não vale derrubar o salvamento.
        }
    }

    // ─── Infra ───────────────────────────────────────────────────────────────

    private function autorizar(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Sem permissão.', 'univer-reviews' ), 403 );
        }
        check_admin_referer( self::NONCE );
    }

    private function voltar( string $msg ): void {
        wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'univer_msg' => $msg ], admin_url( 'admin.php' ) ) );
        exit;
    }

    private function total_avaliacoes( int $origem ): string {
        if ( ! class_exists( 'Univer_Shortcode' ) || ! method_exists( 'Univer_Shortcode', 'fetch_summary' ) ) {
            return '—';
        }
        $s = Univer_Shortcode::fetch_summary(
            (string) get_option( 'univer_api_url', UNIVER_API_URL ),
            (string) get_option( 'univer_workspace_id', '' ),
            (string) $origem
        );
        return is_array( $s ) && isset( $s['total_reviews'] ) ? (string) (int) $s['total_reviews'] : '—';
    }

    /** @return array<int, string> */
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
            $out[ (int) $id ] = $this->rotulo( (int) $id );
        }
        return $out;
    }

    private function rotulo( int $id ): string {
        $status = get_post_status( $id );
        return sprintf( '%d — %s%s', $id, get_the_title( $id ) ?: '(sem título)', $status && 'publish' !== $status ? ' [' . $status . ']' : '' );
    }
}
