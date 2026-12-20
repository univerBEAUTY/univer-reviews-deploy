<?php
/**
 * Compra verificada: dá o selo às avaliações que chegam direto na plataforma.
 *
 * Avaliação com foto ou vídeo (painel do cliente) e as do widget na página
 * do produto vão do navegador para o UniverReviews, que não conhece os
 * pedidos da loja e grava tudo como "não verificada". Aqui, antes de cada
 * busca de hora em hora, as recentes sem selo são conferidas com os pedidos
 * do WooCommerce e só as confirmadas recebem o selo. O status não muda: quem
 * aprova continua sendo a moderação.
 *
 * @package UniverReviews
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Univer_Compra_Verificada {

    private const DIAS = 30;

    /** Pedido nesses status não conta como compra, mesmo que já tenha sido pago. */
    private const NAO_VALEM = [ 'cancelled', 'refunded', 'failed', 'pedidofalhou', 'pending', 'on-hold', 'checkout-draft', 'trash' ];

    public function __construct() {
        // Prioridade 5: roda antes do pull_reviews (10), que já leva o selo.
        add_action( 'univer_sync_reviews', [ $this, 'conferir' ], 5 );
    }

    /**
     * @param bool $gravar false só lista o que receberia o selo.
     * @return array{conferidas:int, confirmadas:string[], falhas:string[]}
     */
    public function conferir( $gravar = true ): array {
        $gravar = false !== $gravar; // o cron chama com '' quando não há argumento
        $out    = [ 'conferidas' => 0, 'confirmadas' => [], 'falhas' => [] ];
        if ( ! function_exists( 'wc_get_orders' ) || '' === (string) get_option( 'univer_api_key', '' ) ) {
            return $out;
        }

        foreach ( $this->sem_selo() as $review ) {
            ++$out['conferidas'];
            $produto = self::produto_woo( (string) ( $review['product_id'] ?? '' ) );
            $quando  = (int) strtotime( (string) ( $review['created_at'] ?? '' ) );
            if ( ! $produto || ! $quando || ! self::comprou( (string) ( $review['author_email'] ?? '' ), $produto, $quando ) ) {
                continue;
            }
            $id = (string) $review['id'];
            if ( $gravar && null === self::api( '/api/v1/reviews/' . rawurlencode( $id ), 'PATCH', [ 'review' => [ 'is_verified_purchase' => true ] ] ) ) {
                $out['falhas'][] = $id;
                continue;
            }
            $out['confirmadas'][] = $id;
        }
        return $out;
    }

    /**
     * O e-mail tem um pedido pago, com o produto, anterior à avaliação?
     *
     * Usa a data de pagamento em vez da lista de status pagos do Woo: lojas
     * com status próprios de entrega ("entregue", "em trânsito") ficam fora
     * de wc_get_is_paid_statuses().
     */
    public static function comprou( string $email, int $produto, int $quando ): bool {
        return null !== self::pedido_da_compra( $email, $produto, $quando );
    }

    /** O pedido pago mais recente com o produto, anterior à avaliação. */
    public static function pedido_da_compra( string $email, int $produto, int $quando ): ?WC_Order {
        $email = sanitize_email( $email );
        if ( '' === $email ) {
            return null;
        }
        $cliente = get_user_by( 'email', $email );
        $pedidos = wc_get_orders( [
            'customer' => $cliente ? [ $email, (int) $cliente->ID ] : $email,
            'type'     => 'shop_order',
            'limit'    => -1,
            'orderby'  => 'date',
            'order'    => 'DESC',
        ] );
        foreach ( $pedidos as $pedido ) {
            $pago = $pedido->get_date_paid();
            if ( ! $pago || $pago->getTimestamp() > $quando || in_array( $pedido->get_status(), self::NAO_VALEM, true ) ) {
                continue;
            }
            foreach ( $pedido->get_items() as $item ) {
                if ( (int) $item->get_product_id() === $produto ) {
                    return $pedido;
                }
            }
        }
        return null;
    }

    /** Avaliações recentes do widget, pendentes ou aprovadas, ainda sem selo. */
    private function sem_selo(): array {
        $desde  = gmdate( 'Y-m-d', time() - self::DIAS * DAY_IN_SECONDS );
        $out    = [];
        $pagina = 1;
        do {
            $r = self::api( '/api/v1/reviews?source=widget&per_page=100&from=' . $desde . '&page=' . $pagina );
            foreach ( (array) ( $r['data'] ?? [] ) as $review ) {
                if ( empty( $review['is_verified_purchase'] ) && in_array( $review['status'] ?? '', [ 'pending', 'approved' ], true ) ) {
                    $out[] = $review;
                }
            }
            $total = (int) ( $r['meta']['total_pages'] ?? 1 );
            ++$pagina;
        } while ( $pagina <= $total && $pagina <= 10 );
        return $out;
    }

    /** id do produto na plataforma → id no WooCommerce (0 se não for daqui). */
    public static function produto_woo( string $id ): int {
        if ( '' === $id ) {
            return 0;
        }
        $chave = 'univer_produto_woo_' . md5( $id );
        $woo   = get_transient( $chave );
        if ( false === $woo ) {
            $r = self::api( '/api/v1/products/' . rawurlencode( $id ) );
            if ( null === $r ) {
                return 0;
            }
            $woo = (int) ( $r['data']['platform_product_id'] ?? 0 );
            set_transient( $chave, $woo, DAY_IN_SECONDS );
        }
        return (int) $woo;
    }

    public static function api( string $endpoint, string $method = 'GET', ?array $data = null ): ?array {
        $args = [
            'method'  => $method,
            'timeout' => 15,
            'headers' => [
                'Authorization'   => 'Bearer ' . (string) get_option( 'univer_api_key', '' ),
                'X-Plugin-Source' => 'wordpress/' . UNIVER_VERSION,
                'Content-Type'    => 'application/json',
                'Accept'          => 'application/json',
            ],
        ];
        if ( null !== $data ) {
            $args['body'] = wp_json_encode( $data );
        }
        $r    = wp_remote_request( rtrim( (string) get_option( 'univer_api_url', UNIVER_API_URL ), '/' ) . $endpoint, $args );
        $code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
        if ( $code < 200 || $code >= 300 ) {
            if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
                error_log( '[UniverReviews][compra-verificada] ' . $method . ' HTTP ' . $code ); // phpcs:ignore
            }
            return null;
        }
        return (array) json_decode( (string) wp_remote_retrieve_body( $r ), true );
    }
}
