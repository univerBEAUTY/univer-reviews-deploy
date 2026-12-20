<?php
/**
 * Ponte com o Univer Comando: leva as avaliações negativas para a equipe.
 *
 * Avaliação com foto ou vídeo e a do widget vão do navegador direto para o
 * UniverReviews e só viram comentário no WordPress depois de aprovadas, então
 * as negativas que ninguém aprovou não chegavam ao Comando. De hora em hora,
 * cada avaliação de 1 a 3 estrelas ainda não publicada passa a existir lá:
 *
 *   - em Avaliações (UVA): pendente cai em "Responder", recusada em
 *     "Recusadas". Responder, aprovar ou recusar ali já atualiza a plataforma
 *     pelo Univer_SaaS_Sync, porque o comentário leva o _univer_review_id;
 *   - em Casos (UCS): um caso ligado ao pedido da compra. Queixas do mesmo
 *     pedido ficam no mesmo caso.
 *
 * Sem o Univer Comando ativo, não faz nada.
 *
 * @package UniverReviews
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Univer_Ponte_Comando {

    private const OPCAO  = 'univer_ponte_comando'; // id da avaliação => [ comentario, caso ]
    private const ORIGEM = 'avaliacao';            // coluna do UCS: até 10 caracteres
    private const NOTA   = 3;
    private const DIAS   = 90;

    public function __construct() {
        // Prioridade 6: depois da conferência de compra (5), que já põe o selo.
        add_action( 'univer_sync_reviews', [ $this, 'levar' ], 6 );
    }

    /**
     * @param bool $gravar false só devolve o que seria feito.
     * @return array<string, array{nota:int, status:string, pedido:int}> por id da avaliação
     */
    public function levar( $gravar = true ): array {
        $gravar = false !== $gravar; // o cron chama com '' quando não há argumento
        if ( ! self::comando_ativo() || '' === (string) get_option( 'univer_api_key', '' ) ) {
            return [];
        }
        $feitas = get_option( self::OPCAO, [] );
        $feitas = is_array( $feitas ) ? $feitas : [];
        $out    = [];
        $grupos = []; // pedido => avaliações desta rodada

        foreach ( $this->negativas() as $review ) {
            $id = (string) $review['id'];
            if ( isset( $feitas[ $id ] ) ) {
                continue;
            }
            $produto = Univer_Compra_Verificada::produto_woo( (string) ( $review['product_id'] ?? '' ) );
            $quando  = (int) strtotime( (string) ( $review['created_at'] ?? '' ) );
            if ( ! $produto || ! $quando || 'product' !== get_post_type( $produto ) ) {
                continue; // produto ainda não existe aqui: tenta na próxima rodada
            }
            $pedido     = Univer_Compra_Verificada::pedido_da_compra( (string) ( $review['author_email'] ?? '' ), $produto, $quando );
            $out[ $id ] = [ 'nota' => (int) $review['rating'], 'status' => (string) $review['status'], 'pedido' => $pedido ? $pedido->get_id() : 0 ];
            if ( ! $gravar ) {
                continue;
            }
            // Guarda a cada avaliação: se algo falhar no meio, a próxima rodada não duplica.
            $feitas[ $id ] = [ 'comentario' => $this->comentario( $review, $produto, $quando ), 'caso' => 0 ];
            update_option( self::OPCAO, $feitas, false );
            if ( $pedido ) {
                $grupos[ $pedido->get_id() ]['pedido']        = $pedido;
                $grupos[ $pedido->get_id() ]['linhas'][ $id ] = [ $review, $produto, $quando ];
            }
        }

        foreach ( $grupos as $g ) {
            $caso = $this->caso( $g['pedido'], $g['linhas'] );
            foreach ( array_keys( $g['linhas'] ) as $id ) {
                $feitas[ $id ]['caso'] = $caso;
            }
            update_option( self::OPCAO, $feitas, false );
        }
        return $out;
    }

    private static function comando_ativo(): bool {
        return class_exists( 'WooCommerce' ) && class_exists( 'UVA' ) && class_exists( 'UCS' );
    }

    /** Avaliações de cliente (loja ou widget), de 1 a 3 estrelas, que não estão na loja. */
    private function negativas(): array {
        $desde = gmdate( 'Y-m-d', time() - self::DIAS * DAY_IN_SECONDS );
        $out   = [];
        for ( $nota = 1; $nota <= self::NOTA; $nota++ ) {
            $r = Univer_Compra_Verificada::api( '/api/v1/reviews?per_page=100&rating=' . $nota . '&from=' . $desde );
            foreach ( (array) ( $r['data'] ?? [] ) as $review ) {
                if ( ! empty( $review['id'] )
                    && in_array( $review['source'] ?? '', [ 'widget', 'woo' ], true )
                    && in_array( $review['status'] ?? '', [ 'pending', 'rejected', 'hidden' ], true ) ) {
                    $out[] = $review;
                }
            }
        }
        return $out;
    }

    /** Cria o comentário da avaliação no WordPress, ou devolve o que já existe. */
    private function comentario( array $review, int $produto, int $quando ): int {
        $existe = get_comments( [
            'meta_key'   => '_univer_review_id', // phpcs:ignore WordPress.DB.SlowDBQuery
            'meta_value' => (string) $review['id'], // phpcs:ignore WordPress.DB.SlowDBQuery
            'status'     => [ 'all', 'trash', 'spam' ],
            'number'     => 1,
            'fields'     => 'ids',
        ] );
        if ( $existe ) {
            return (int) $existe[0];
        }

        $email    = sanitize_email( (string) ( $review['author_email'] ?? '' ) );
        $cliente  = $email ? get_user_by( 'email', $email ) : false;
        $recusada = 'pending' !== $review['status'];
        $data     = gmdate( 'Y-m-d H:i:s', $quando );
        // As metas vão junto na criação: o UVA lê a nota logo depois do insert,
        // e _univer_synced impede o reenvio de hora em hora de duplicá-la.
        $meta = [
            'rating'            => (int) $review['rating'],
            'verified'          => empty( $review['is_verified_purchase'] ) ? 0 : 1,
            '_univer_review_id' => sanitize_text_field( (string) $review['id'] ),
            '_univer_synced'    => 1,
            '_univer_synced_at' => current_time( 'mysql', true ),
        ];
        if ( $recusada ) {
            $meta['uva_motivo'] = 'recusada no UniverReviews';
        }
        return (int) wp_insert_comment( wp_slash( [
            'comment_post_ID'      => $produto,
            'comment_author'       => sanitize_text_field( (string) ( $review['author_name'] ?? '' ) ) ?: 'Cliente',
            'comment_author_email' => $email,
            'comment_content'      => self::texto( $review ),
            'comment_type'         => 'review',
            'comment_approved'     => $recusada ? 'trash' : 0,
            'comment_date_gmt'     => $data,
            'comment_date'         => get_date_from_gmt( $data ),
            'user_id'              => $cliente ? (int) $cliente->ID : 0,
            'comment_meta'         => $meta,
        ] ) );
    }

    /** Abre um caso no pedido; se já houver um em andamento, usa esse. */
    private function caso( WC_Order $pedido, array $linhas ): int {
        global $wpdb;
        $blocos = [];
        $piores = [];
        foreach ( $linhas as [ $review, $produto, $quando ] ) {
            $piores[] = (int) $review['rating'];
            $blocos[] = sprintf( "%d★ em %s, %s\n%s", (int) $review['rating'], get_the_title( $produto ), wp_date( 'd/m/Y', $quando ), self::texto( $review ) );
        }
        $relato = implode( "\n\n", $blocos );

        $ativo = (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM ' . UCS::t() . " WHERE order_id = %d AND status <> 'resolvido' ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL
            $pedido->get_id()
        ) );
        if ( $ativo ) {
            $pedido->add_order_note( sprintf( "Avaliação negativa ligada ao caso #%d:\n%s", $ativo, $relato ) );
            return $ativo;
        }
        return (int) UCS::abrir( $pedido, self::ORIGEM, [
            'problemas' => [ sprintf( 'avaliação %d★', min( $piores ) ) ],
            'texto'     => $relato,
        ] );
    }

    private static function texto( array $review ): string {
        return sanitize_textarea_field( trim( ( $review['title'] ?? '' ) . "\n" . ( $review['body'] ?? '' ) ) );
    }
}
