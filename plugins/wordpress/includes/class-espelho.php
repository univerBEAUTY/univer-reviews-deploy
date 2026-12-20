<?php
/**
 * Espelho: cópia local de todas as avaliações da plataforma, para o hub do
 * Univer Comando filtrar, contar e buscar sem depender de 200 páginas de API.
 *
 * Fica em tabela própria, e não nos comentários do WooCommerce, de propósito:
 * importar o histórico como comentário mudaria as notas da loja, poderia
 * creditar pontos antigos e misturaria avaliação de IA com a de cliente.
 *
 *   completo()  uma vez por dia: relê tudo e descobre o que foi apagado lá;
 *   recente()   de hora em hora: pendentes e as mais novas.
 *
 * Também leva para a loja o que foi decidido no painel do UniverReviews: o
 * pull só traz aprovação, então recusa e exclusão nunca chegavam.
 *
 * @package UniverReviews
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Univer_Espelho {

    private const VERSAO     = '1';
    private const CRON       = 'univer_espelho_completo';
    private const POR_PAGINA = 100;
    private const PARALELO   = 5;
    private const DETALHES   = 120; // por rodada; a API aceita 600 chamadas por minuto, divididas com a equipe

    /** Verdadeiro enquanto aplica na loja algo que já veio da plataforma (ver Univer_SaaS_Sync). */
    public static bool $aplicando = false;

    public function __construct() {
        add_action( 'univer_sync_reviews', [ $this, 'recente' ], 8 );
        add_action( self::CRON, [ $this, 'completo' ] );
        add_action( 'init', static function (): void {
            if ( self::ativo() && ! wp_next_scheduled( self::CRON ) ) {
                wp_schedule_event( time() + 60, 'daily', self::CRON );
            }
        } );
    }

    /** O espelho só serve ao hub, que vive no Univer Comando. */
    public static function ativo(): bool {
        return class_exists( 'WooCommerce' ) && class_exists( 'UVA' ) && '' !== (string) get_option( 'univer_api_key', '' );
    }

    public static function tabela(): string {
        global $wpdb;
        return $wpdb->prefix . 'univer_avaliacoes';
    }

    public static function pronto(): bool {
        return (bool) get_option( 'univer_espelho_em', 0 );
    }

    public static function sql_tabela(): string {
        global $wpdb;
        return 'CREATE TABLE ' . self::tabela() . " (
            id char(36) NOT NULL,
            escopo varchar(12) NOT NULL DEFAULT 'loja',
            produto bigint(20) unsigned NOT NULL DEFAULT 0,
            produto_nome varchar(200) NOT NULL DEFAULT '',
            nota tinyint(1) unsigned NOT NULL DEFAULT 0,
            status varchar(10) NOT NULL DEFAULT '',
            origem varchar(30) NOT NULL DEFAULT '',
            verificada tinyint(1) NOT NULL DEFAULT 0,
            ia tinyint(1) NOT NULL DEFAULT 0,
            autor varchar(120) NOT NULL DEFAULT '',
            email varchar(254) NOT NULL DEFAULT '',
            titulo varchar(200) NOT NULL DEFAULT '',
            texto text NULL,
            criada datetime NOT NULL,
            midia smallint(5) unsigned NULL,
            respondida tinyint(1) NOT NULL DEFAULT 0,
            rodada int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY status_criada (status,criada),
            KEY produto (produto),
            KEY midia (midia)
        ) " . $wpdb->get_charset_collate() . ';';
    }

    private static function instalar(): void {
        if ( self::VERSAO === get_option( 'univer_espelho_db' ) ) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( self::sql_tabela() );
        update_option( 'univer_espelho_db', self::VERSAO, false );
    }

    // ─── Atualização ─────────────────────────────────────────────────────────

    /** @return array{lidas:int, apagadas:int, loja:int, ok:bool} */
    public function completo(): array {
        global $wpdb;
        $out = [ 'lidas' => 0, 'apagadas' => 0, 'loja' => 0, 'ok' => false ];
        if ( ! self::ativo() ) {
            return $out;
        }
        self::instalar();
        $rodada = time();
        $base   = '/api/v1/reviews?sort=created_at&dir=asc&per_page=' . self::POR_PAGINA . '&page=';
        $um     = Univer_Compra_Verificada::api( $base . '1' );
        if ( null === $um ) {
            return $out;
        }
        $produtos = self::produtos();
        $paginas  = (int) ( $um['meta']['total_pages'] ?? 1 );
        $out['lidas'] += self::gravar( (array) ( $um['data'] ?? [] ), $produtos, $rodada );
        $inteiro  = null !== $produtos;

        for ( $p = 2; $p <= $paginas; $p += self::PARALELO ) {
            $lote = [];
            foreach ( range( $p, min( $p + self::PARALELO - 1, $paginas ) ) as $n ) {
                $lote[ $n ] = $base . $n;
            }
            foreach ( self::varias( $lote ) as $r ) {
                if ( null === $r ) {
                    $inteiro = false;
                    continue;
                }
                $out['lidas'] += self::gravar( (array) ( $r['data'] ?? [] ), $produtos, $rodada );
            }
        }

        // Só procura exclusões se leu tudo; página que falhou não é exclusão.
        if ( $inteiro ) {
            $sumiram = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::tabela() . ' WHERE rodada < %d LIMIT 200', $rodada ) ); // phpcs:ignore WordPress.DB.PreparedSQL
            // Comentário ligado a uma avaliação apagada lá antes de o espelho existir.
            $orfaos  = $wpdb->get_col(
                "SELECT m.meta_value FROM {$wpdb->comments} c
                 JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = '_univer_review_id'
                 LEFT JOIN " . self::tabela() . " e ON e.id = m.meta_value
                 WHERE c.comment_approved = '1' AND e.id IS NULL LIMIT 200" // phpcs:ignore WordPress.DB.PreparedSQL
            );
            $out['apagadas'] = $this->conferir( array_merge( $sumiram, $orfaos ) );
            update_option( 'univer_espelho_em', time(), false );
            $out['ok'] = true;
        }
        $out['loja'] = $this->aplicar_na_loja();
        return $out;
    }

    /** @return array{lidas:int, loja:int, ok:bool} */
    public function recente(): array {
        global $wpdb;
        $out = [ 'lidas' => 0, 'loja' => 0, 'ok' => false ];
        if ( ! self::ativo() || ! self::pronto() ) {
            return $out;
        }
        $produtos = self::produtos();
        $rodada   = time();
        $base     = '/api/v1/reviews?sort=created_at&dir=desc&per_page=' . self::POR_PAGINA;
        $respostas = self::varias( [ 'p1' => $base . '&page=1', 'p2' => $base . '&page=2', 'pendentes' => $base . '&status=pending&page=1' ] );
        foreach ( $respostas as $r ) {
            if ( null === $r ) {
                return $out;
            }
            $out['lidas'] += self::gravar( (array) ( $r['data'] ?? [] ), $produtos, $rodada );
        }
        for ( $p = 2; $p <= (int) ( $respostas['pendentes']['meta']['total_pages'] ?? 1 ); $p++ ) {
            $r = Univer_Compra_Verificada::api( $base . '&status=pending&page=' . $p );
            if ( null === $r ) {
                return $out;
            }
            $out['lidas'] += self::gravar( (array) ( $r['data'] ?? [] ), $produtos, $rodada );
        }
        // Estava pendente aqui e não está mais lá: alguém decidiu no painel.
        $this->conferir( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::tabela() . " WHERE status = 'pending' AND rodada < %d LIMIT 200", $rodada ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        $this->detalhar();
        $out['loja'] = $this->aplicar_na_loja();
        $out['ok']   = true;
        update_option( 'univer_espelho_recente', time(), false );
        return $out;
    }

    /** Relê avaliações uma a uma; a que a plataforma diz não existir sai do espelho. */
    private function conferir( array $ids ): int {
        global $wpdb;
        $apagadas = 0;
        $produtos = self::produtos();
        foreach ( array_chunk( $ids, self::PARALELO ) as $grupo ) {
            $lote = [];
            foreach ( $grupo as $id ) {
                $lote[ $id ] = '/api/v1/reviews/' . rawurlencode( (string) $id );
            }
            $sumiu = [];
            foreach ( self::varias( $lote, $sumiu ) as $r ) {
                if ( ! empty( $r['data']['id'] ) ) {
                    self::gravar( [ $r['data'] ], $produtos, time() );
                }
            }
            foreach ( $sumiu as $id ) {
                self::recusar_comentario( self::comentario( (string) $id ), 'apagada no UniverReviews' );
                $wpdb->delete( self::tabela(), [ 'id' => $id ] );
                ++$apagadas;
            }
        }
        return $apagadas;
    }

    /** Conta fotos, vídeos e respostas, que a lista da API não traz. Novas primeiro. */
    private function detalhar(): void {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::tabela() . " WHERE midia IS NULL AND status IN ('pending','approved') AND ia = 0 ORDER BY criada DESC LIMIT %d", self::DETALHES ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        foreach ( array_chunk( $ids, self::PARALELO ) as $grupo ) {
            self::detalhes( $grupo );
        }
    }

    /**
     * Dados completos (com mídia e respostas) de algumas avaliações, guardando as contagens.
     *
     * @return array<string, array>
     */
    public static function detalhes( array $ids ): array {
        global $wpdb;
        $out = [];
        foreach ( array_chunk( $ids, self::PARALELO ) as $grupo ) {
            $lote = [];
            foreach ( $grupo as $id ) {
                $lote[ $id ] = '/api/v1/reviews/' . rawurlencode( (string) $id );
            }
            foreach ( self::varias( $lote ) as $id => $r ) {
                if ( empty( $r['data']['id'] ) ) {
                    continue;
                }
                $out[ $id ] = $r['data'];
                $wpdb->update( self::tabela(), [
                    'midia'      => count( (array) ( $r['data']['media'] ?? [] ) ),
                    'respondida' => empty( $r['data']['replies'] ) ? 0 : 1,
                ], [ 'id' => $id ] );
            }
        }
        return $out;
    }

    // ─── Plataforma → loja ───────────────────────────────────────────────────

    /** Comentário aprovado aqui, mas recusado, oculto ou pendente lá. Reconfere antes de mexer. */
    private function aplicar_na_loja(): int {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT c.comment_ID cid, e.id FROM {$wpdb->comments} c
             JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = '_univer_review_id'
             JOIN " . self::tabela() . " e ON e.id = m.meta_value
             WHERE c.comment_approved = '1' AND e.status <> 'approved' LIMIT 100" // phpcs:ignore WordPress.DB.PreparedSQL
        );
        $feitas = 0;
        foreach ( (array) $rows as $row ) {
            // O espelho pode estar atrasado em relação a uma aprovação feita agora na loja.
            $agora = Univer_Compra_Verificada::api( '/api/v1/reviews/' . rawurlencode( $row->id ) );
            $st    = (string) ( $agora['data']['status'] ?? '' );
            if ( '' === $st ) {
                continue;
            }
            $wpdb->update( self::tabela(), [ 'status' => $st ], [ 'id' => $row->id ] );
            if ( in_array( $st, [ 'rejected', 'hidden', 'spam' ], true ) ) {
                self::recusar_comentario( (int) $row->cid, 'recusada no UniverReviews' );
                ++$feitas;
            } elseif ( 'pending' === $st ) {
                self::status_comentario( (int) $row->cid, 'hold' );
                ++$feitas;
            }
        }
        return $feitas;
    }

    public static function comentario( string $review_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = '_univer_review_id' AND meta_value = %s LIMIT 1", $review_id ) );
    }

    public static function recusar_comentario( int $comentario, string $motivo ): void {
        if ( $comentario ) {
            update_comment_meta( $comentario, 'uva_motivo', $motivo ); // aba "Recusadas" do Comando
            self::status_comentario( $comentario, 'trash' );
        }
    }

    /** Muda o comentário sem devolver a mudança para a plataforma, de onde ela veio. */
    public static function status_comentario( int $comentario, string $status ): void {
        self::$aplicando = true;
        try {
            wp_set_comment_status( $comentario, $status );
        } finally {
            self::$aplicando = false;
        }
    }

    // ─── Banco e API ─────────────────────────────────────────────────────────

    /**
     * Produtos da plataforma: id => [ escopo, id no Woo, nome ]. null se a API falhou.
     * O workspace também guarda os cursos do UniverCampus, que não são da loja.
     */
    private static function produtos(): ?array {
        static $mapa = null;
        if ( null !== $mapa ) {
            return $mapa;
        }
        $out    = [];
        $pagina = 1;
        do {
            $r = Univer_Compra_Verificada::api( '/api/v1/products?per_page=100&page=' . $pagina );
            if ( null === $r ) {
                return null;
            }
            foreach ( (array) ( $r['data'] ?? [] ) as $p ) {
                $woo             = (string) ( $p['platform_product_id'] ?? '' );
                $loja            = ctype_digit( $woo );
                $out[ $p['id'] ] = [ $loja ? 'loja' : 'curso', $loja ? (int) $woo : 0, (string) ( $p['title'] ?? '' ) ];
            }
        } while ( $pagina++ < (int) ( $r['meta']['total_pages'] ?? 1 ) );
        return $mapa = $out;
    }

    /** Insere ou atualiza avaliações como a API as devolve. */
    public static function gravar( array $reviews, ?array $produtos, int $rodada ): int {
        global $wpdb;
        $linhas = [];
        foreach ( $reviews as $r ) {
            if ( empty( $r['id'] ) ) {
                continue;
            }
            $pid                      = (string) ( $r['product_id'] ?? '' );
            [ $escopo, $woo, $nome ] = $produtos[ $pid ] ?? [ 'sem_produto', 0, '' ];
            $linhas[] = $wpdb->prepare(
                '(%s,%s,%d,%s,%d,%s,%s,%d,%d,%s,%s,%s,%s,%s,%d)',
                $r['id'], $escopo, $woo, mb_substr( $nome, 0, 200 ), (int) ( $r['rating'] ?? 0 ), (string) ( $r['status'] ?? '' ),
                mb_substr( (string) ( $r['source'] ?? '' ), 0, 30 ), empty( $r['is_verified_purchase'] ) ? 0 : 1, empty( $r['ai_is_synthetic'] ) ? 0 : 1,
                mb_substr( (string) ( $r['author_name'] ?? '' ), 0, 120 ), mb_substr( (string) ( $r['author_email'] ?? '' ), 0, 254 ),
                mb_substr( (string) ( $r['title'] ?? '' ), 0, 200 ), (string) ( $r['body'] ?? '' ),
                gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) ( $r['created_at'] ?? '' ) ) ), $rodada
            );
        }
        if ( ! $linhas ) {
            return 0;
        }
        $campos = [ 'escopo', 'produto', 'produto_nome', 'nota', 'status', 'origem', 'verificada', 'ia', 'autor', 'email', 'titulo', 'texto', 'criada', 'rodada' ];
        // Sem o mapa de produtos (API falhou), não troca um escopo certo por "sem produto".
        $muda = null === $produtos ? array_slice( $campos, 3 ) : $campos;
        $wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
            'INSERT INTO ' . self::tabela() . ' (id,' . implode( ',', $campos ) . ') VALUES ' . implode( ',', $linhas )
            . ' ON DUPLICATE KEY UPDATE ' . implode( ',', array_map( static fn( $c ) => "$c=VALUES($c)", $muda ) )
        );
        return count( $linhas );
    }

    /**
     * Várias leituras da API ao mesmo tempo.
     *
     * @param array $sumiu recebe as chaves que a API respondeu com 404.
     * @return array<int|string, array|null>
     */
    private static function varias( array $endpoints, array &$sumiu = [] ): array {
        $base = rtrim( (string) get_option( 'univer_api_url', UNIVER_API_URL ), '/' );
        $reqs = [];
        foreach ( $endpoints as $k => $e ) {
            $reqs[ $k ] = [
                'url'     => $base . $e,
                'type'    => 'GET',
                'headers' => [ 'Authorization' => 'Bearer ' . (string) get_option( 'univer_api_key', '' ), 'Accept' => 'application/json' ],
            ];
        }
        $out = [];
        foreach ( \WpOrg\Requests\Requests::request_multiple( $reqs, [ 'timeout' => 25 ] ) as $k => $r ) {
            $code = $r instanceof \WpOrg\Requests\Response ? (int) $r->status_code : 0;
            $json = 200 === $code ? json_decode( $r->body, true ) : null;
            if ( 404 === $code && is_array( json_decode( $r->body, true ) ) ) {
                $sumiu[] = $k; // 404 da própria API, não de um proxy no caminho
            }
            $out[ $k ] = is_array( $json ) ? $json : null;
        }
        return $out;
    }
}
