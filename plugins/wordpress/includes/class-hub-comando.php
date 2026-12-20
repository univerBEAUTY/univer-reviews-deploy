<?php
/**
 * Hub do Univer Comando: todas as avaliações em uma tela só.
 *
 * Lista o espelho (Univer_Espelho) com filtros, números e ações. Aprovar,
 * recusar e responder vão primeiro para a plataforma; só depois de ela
 * confirmar é que o espelho e o comentário da loja mudam.
 *
 * A nota mostrada aqui considera só avaliação de cliente. As geradas por IA
 * aparecem marcadas e com contagem separada.
 *
 * @package UniverReviews
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Univer_Hub_Comando {

    public const SLUG      = 'univer-console-avaliacoes-todas';
    private const CAP      = 'moderate_comments'; // a mesma da tela Avaliações do Comando
    private const POR_PAG  = 25;
    private const MOTIVOS  = [ 'ofensa ou palavrão', 'dado pessoal (telefone, endereço)', 'não é sobre o produto', 'spam ou duplicada' ];

    public function __construct() {
        if ( ! is_admin() ) {
            add_action( 'admin_bar_menu', [ $this, 'barra' ], 98 );
            return;
        }
        add_action( 'admin_menu', [ $this, 'menu' ], 32 );
        add_action( 'admin_bar_menu', [ $this, 'barra' ], 98 );
        add_action( 'uva_nav', [ $this, 'link_nav' ] );
        add_action( 'admin_post_univer_hub', [ $this, 'acao' ] );
        add_action( 'admin_post_univer_hub_atualizar', [ $this, 'atualizar' ] );
    }

    public static function url( array $q = [] ): string {
        return add_query_arg( $q, admin_url( 'admin.php?page=' . self::SLUG ) );
    }

    // ─── Entradas: menu, barra e navegação do Comando ────────────────────────

    public function menu(): void {
        if ( ! Univer_Espelho::ativo() ) {
            return;
        }
        $n = self::pendentes();
        add_submenu_page( 'univer-console', 'Todas as avaliações', 'Todas as avaliações' . ( $n ? ' <span class="awaiting-mod">' . $n . '</span>' : '' ), self::CAP, self::SLUG, [ $this, 'tela' ] );
    }

    public function barra( $bar ): void {
        if ( ! is_admin_bar_showing() || ! current_user_can( self::CAP ) || ! Univer_Espelho::ativo() ) {
            return;
        }
        $n = self::pendentes();
        if ( $n ) {
            $bar->add_node( [ 'parent' => 'uva', 'id' => 'uva-hub', 'title' => $n . ' esperando no UniverReviews', 'href' => self::url( [ 'status' => 'pending' ] ) ] );
        }
    }

    /** Chip "Todas" na navegação das telas Avaliações e Perguntas do Comando. */
    public function link_nav(): void {
        if ( ! Univer_Espelho::ativo() ) {
            return;
        }
        $n = self::pendentes();
        printf( '<a class="uva-chip %s" href="%s"><span aria-hidden="true">≡</span>Todas%s</a>', $n ? 'hot' : '', esc_url( self::url() ), $n ? '<em>' . (int) $n . '</em>' : '' );
    }

    private static function pendentes(): int {
        static $n = null;
        if ( null === $n ) {
            global $wpdb;
            $n = Univer_Espelho::pronto()
                ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Univer_Espelho::tabela() . " WHERE status = 'pending' AND escopo = 'loja'" ) // phpcs:ignore WordPress.DB.PreparedSQL
                : 0;
        }
        return $n;
    }

    // ─── Ações ───────────────────────────────────────────────────────────────

    public function atualizar(): void {
        $this->autorizar();
        $espelho = new Univer_Espelho();
        $r       = Univer_Espelho::pronto() ? $espelho->recente() : $espelho->completo();
        $this->voltar( $r['ok'] ? 'atualizado' : 'api' );
    }

    public function acao(): void {
        $this->autorizar();
        // phpcs:disable WordPress.Security.NonceVerification -- autorizar() já conferiu
        $acao   = sanitize_key( (string) ( $_POST['acao'] ?? '' ) );
        $ids    = array_values( array_filter( array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['ids'] ?? [] ) ), static fn( $id ) => (bool) preg_match( '/^[0-9a-f-]{36}$/', $id ) ) );
        $motivo = sanitize_text_field( wp_unslash( (string) ( $_POST['motivo'] ?? '' ) ) );
        $texto  = trim( sanitize_textarea_field( wp_unslash( (string) ( $_POST['resposta'] ?? '' ) ) ) );
        // phpcs:enable
        if ( ! $ids ) {
            $this->voltar( 'nenhuma' );
        }
        if ( 'recusar' === $acao && ! in_array( $motivo, self::MOTIVOS, true ) ) {
            $this->voltar( 'motivo' );
        }
        if ( 'responder' === $acao && '' === $texto ) {
            $this->voltar( 'resposta' );
        }
        $feitas = 0;
        foreach ( array_slice( $ids, 0, 'responder' === $acao ? 1 : self::POR_PAG ) as $id ) {
            $ok = match ( $acao ) {
                'aprovar'   => self::decidir( $id, 'approved' ),
                'recusar'   => self::decidir( $id, 'rejected', $motivo ),
                'responder' => self::responder( $id, $texto ),
                default     => false,
            };
            $feitas += $ok ? 1 : 0;
        }
        $this->voltar( $feitas ? 'feito' : 'api', $feitas );
    }

    private static function decidir( string $id, string $status, string $motivo = '' ): bool {
        global $wpdb;
        if ( null === Univer_Compra_Verificada::api( '/api/v1/reviews/' . $id . '/status', 'POST', [ 'status' => $status ] ) ) {
            return false;
        }
        $wpdb->update( Univer_Espelho::tabela(), [ 'status' => $status ], [ 'id' => $id ] );
        // Sem comentário na loja, a aprovada chega pela busca de hora em hora.
        $comentario = Univer_Espelho::comentario( $id );
        if ( $comentario && 'approved' === $status ) {
            delete_comment_meta( $comentario, 'uva_motivo' );
            Univer_Espelho::status_comentario( $comentario, 'approve' );
        } elseif ( $comentario ) {
            Univer_Espelho::recusar_comentario( $comentario, $motivo );
        }
        return true;
    }

    /** Publica a resposta e, se a avaliação ainda não estava na loja, publica junto. */
    private static function responder( string $id, string $texto ): bool {
        global $wpdb;
        $autor = 'Equipe ' . get_bloginfo( 'name' );
        if ( null === Univer_Compra_Verificada::api( '/api/v1/wp/reviews/' . $id . '/reply', 'POST', [ 'body' => $texto, 'author_name' => $autor ] ) ) {
            return false;
        }
        $wpdb->update( Univer_Espelho::tabela(), [ 'respondida' => 1 ], [ 'id' => $id ] );
        $comentario = Univer_Espelho::comentario( $id );
        if ( $comentario ) {
            wp_insert_comment( wp_slash( [
                'comment_post_ID'      => (int) get_comment( $comentario )->comment_post_ID,
                'comment_parent'       => $comentario,
                'comment_author'       => $autor,
                'comment_author_email' => (string) get_option( 'admin_email' ),
                'comment_content'      => $texto,
                'comment_approved'     => 1,
                'user_id'              => get_current_user_id(),
            ] ) );
            update_comment_meta( $comentario, 'uva_respondida', time() );
            delete_comment_meta( $comentario, 'uva_responder' );
        }
        $status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Univer_Espelho::tabela() . ' WHERE id = %s', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        return 'approved' === $status || self::decidir( $id, 'approved' );
    }

    private function autorizar(): void {
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'Sem permissão.', 'univer-reviews' ), 403 );
        }
        check_admin_referer( 'univer_hub' );
    }

    private function voltar( string $msg, int $n = 0 ): void {
        $de = wp_get_referer();
        wp_safe_redirect( add_query_arg( [ 'hub' => $msg, 'n' => $n ], $de ? remove_query_arg( [ 'hub', 'n' ], $de ) : self::url() ) );
        exit;
    }

    // ─── Consulta ────────────────────────────────────────────────────────────

    /** Filtros da URL, já validados. */
    private static function filtros(): array {
        // phpcs:disable WordPress.Security.NonceVerification
        $um = static function ( string $k, array $ok ): string {
            $v = sanitize_key( (string) ( $_GET[ $k ] ?? '' ) );
            return in_array( $v, $ok, true ) ? $v : '';
        };
        return [
            'escopo' => $um( 'escopo', [ 'curso', 'sem_produto', 'todos' ] ) ?: 'loja',
            'status' => $um( 'status', [ 'pending', 'approved', 'rejected', 'hidden' ] ),
            'nota'   => $um( 'nota', [ '1', '2', '3', '4', '5', 'baixa' ] ),
            'tipo'   => $um( 'tipo', [ 'cliente', 'ia' ] ),
            'selo'   => $um( 'selo', [ 'sim', 'nao' ] ),
            'midia'  => $um( 'midia', [ 'sim' ] ),
            'resp'   => $um( 'resp', [ 'sim', 'nao' ] ),
            's'      => trim( sanitize_text_field( wp_unslash( (string) ( $_GET['s'] ?? '' ) ) ) ),
        ];
        // phpcs:enable
    }

    /** Filtros → condição SQL. */
    private static function onde( array $f ): string {
        global $wpdb;
        $w = [ '1=1' ];
        if ( 'todos' !== $f['escopo'] ) {
            $w[] = $wpdb->prepare( 'escopo = %s', $f['escopo'] );
        }
        if ( $f['status'] ) {
            $w[] = $wpdb->prepare( 'status = %s', $f['status'] );
        }
        if ( 'baixa' === $f['nota'] ) {
            $w[] = 'nota BETWEEN 1 AND 3';
        } elseif ( $f['nota'] ) {
            $w[] = $wpdb->prepare( 'nota = %d', (int) $f['nota'] );
        }
        $sim_nao = [ 'selo' => 'verificada', 'resp' => 'respondida' ];
        foreach ( $sim_nao as $k => $coluna ) {
            if ( $f[ $k ] ) {
                $w[] = $coluna . ' = ' . ( 'sim' === $f[ $k ] ? 1 : 0 );
            }
        }
        if ( $f['tipo'] ) {
            $w[] = 'ia = ' . ( 'ia' === $f['tipo'] ? 1 : 0 );
        }
        if ( $f['midia'] ) {
            $w[] = 'midia > 0';
        }
        if ( '' !== $f['s'] ) {
            $like = '%' . $wpdb->esc_like( $f['s'] ) . '%';
            $w[]  = $wpdb->prepare( '(autor LIKE %s OR email LIKE %s OR produto_nome LIKE %s OR titulo LIKE %s OR texto LIKE %s)', $like, $like, $like, $like, $like );
        }
        return implode( ' AND ', $w );
    }

    /** Números do topo, sempre da loja inteira e não do filtro. */
    private static function numeros(): array {
        global $wpdb;
        $t    = Univer_Espelho::tabela();
        $rows = $wpdb->get_results( "SELECT status, ia, nota, verificada, COUNT(*) n, SUM(midia > 0) m, SUM(midia IS NULL) falta FROM {$t} WHERE escopo = 'loja' GROUP BY status, ia, nota, verificada" ); // phpcs:ignore WordPress.DB.PreparedSQL
        $out  = [ 'clientes' => 0, 'ia' => 0, 'verificadas' => 0, 'midia' => 0, 'falta_midia' => 0, 'pendentes' => 0, 'baixas' => 0, 'dist' => array_fill_keys( [ 5, 4, 3, 2, 1 ], 0 ) ];
        foreach ( (array) $rows as $r ) {
            $n = (int) $r->n;
            if ( 'approved' === $r->status && $r->ia ) {
                $out['ia'] += $n;
            } elseif ( 'approved' === $r->status ) {
                $out['clientes']    += $n;
                $out['verificadas'] += $r->verificada ? $n : 0;
                $out['midia']       += (int) $r->m;
                $out['falta_midia'] += (int) $r->falta;
                if ( isset( $out['dist'][ (int) $r->nota ] ) ) {
                    $out['dist'][ (int) $r->nota ] += $n;
                }
            } elseif ( 'pending' === $r->status ) {
                $out['pendentes'] += $n;
            }
            if ( 'approved' !== $r->status && ! $r->ia && $r->nota >= 1 && $r->nota <= 3 ) {
                $out['baixas'] += $n;
            }
        }
        $soma = 0;
        foreach ( $out['dist'] as $nota => $n ) {
            $soma += $nota * $n;
        }
        $out['media'] = $out['clientes'] ? $soma / $out['clientes'] : 0;
        return $out;
    }

    // ─── Tela ────────────────────────────────────────────────────────────────

    public function tela(): void {
        if ( ! current_user_can( self::CAP ) ) {
            return;
        }
        UVA::css();
        self::css();
        $msg = sanitize_key( (string) ( $_GET['hub'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
        $n   = absint( $_GET['n'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
        $avisos = [
            'feito'      => [ '', sprintf( '✓ Pronto: %d %s.', $n, 1 === $n ? 'avaliação' : 'avaliações' ) ],
            'atualizado' => [ '', '✓ Lista atualizada com a UniverReviews.' ],
            'nenhuma'    => [ 'err', 'Marque pelo menos uma avaliação.' ],
            'motivo'     => [ 'err', 'Para recusar, escolha o motivo.' ],
            'resposta'   => [ 'err', 'Escreva a resposta antes de enviar.' ],
            'api'        => [ 'err', 'A UniverReviews não respondeu. Nada foi alterado; tente de novo em alguns minutos.' ],
        ];
        ?>
<div class="wrap uva uvh">
    <header class="uva-hd">
        <div class="uva-ic" aria-hidden="true">≡</div>
        <div class="uva-tt">
            <span class="uva-eyebrow">Univer Comando · Avaliações</span>
            <h1>Todas as avaliações</h1>
            <p><?php echo esc_html( self::atualizada_ha() ); ?></p>
        </div>
        <form class="uva-hd-r" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'univer_hub' ); ?><input type="hidden" name="action" value="univer_hub_atualizar">
            <button class="uva-b gh"><?php echo Univer_Espelho::pronto() ? 'Atualizar agora' : 'Trazer todas as avaliações'; ?></button>
        </form>
    </header>
    <?php self::navegacao(); ?>
    <?php if ( isset( $avisos[ $msg ] ) ) : ?>
        <div class="uva-toast <?php echo esc_attr( $avisos[ $msg ][0] ); ?>" role="status"><?php echo esc_html( $avisos[ $msg ][1] ); ?></div>
    <?php endif; ?>
        <?php
        if ( Univer_Espelho::pronto() ) {
            $this->painel();
        } else {
            echo '<div class="uva-vazio"><div>≡</div><b>O hub ainda está vazio</b>A primeira carga roda sozinha em instantes, ou clique em “Trazer todas as avaliações”. Leva menos de um minuto.</div>';
        }
        echo '</div>';
    }

    private static function atualizada_ha(): string {
        $em = max( (int) get_option( 'univer_espelho_em', 0 ), (int) get_option( 'univer_espelho_recente', 0 ) );
        return $em ? 'Direto da UniverReviews · atualizada há ' . human_time_diff( $em ) : 'Direto da UniverReviews';
    }

    /** Tudo o que é conversa com cliente, em um lugar. */
    private static function navegacao(): void {
        $perguntas = (int) get_option( 'uvp_n', 0 );
        $casos     = 0;
        if ( class_exists( 'UCS' ) && method_exists( 'UCS', 'contagem' ) ) {
            $c     = (array) UCS::contagem();
            $casos = array_sum( array_map( 'intval', array_diff_key( $c, [ 'resolvido' => 1 ] ) ) );
        }
        $links = [
            [ '≡', 'Todas', self::url(), self::pendentes(), true ],
            [ '★', 'Moderação da loja', UVA::url(), UVA::conta( 'fila' ) + UVA::conta( 'responder' ), false ],
            [ '?', 'Perguntas', admin_url( 'admin.php?page=univer-console-perguntas' ), $perguntas, false ],
            [ '⚑', 'Casos', admin_url( 'admin.php?page=univer-console-casos' ), $casos, false ],
            [ '◳', 'Loja e entrega', UVA::url( [ 'aba' => 'loja' ] ), 0, false ],
            [ '▦', 'Vitrine', admin_url( 'admin.php?page=univer-console-vitrine-av' ), 0, false ],
        ];
        echo '<nav class="uva-tabs uvh-nav" aria-label="Comunicação com clientes">';
        foreach ( $links as [ $ic, $rotulo, $url, $n, $aqui ] ) {
            printf(
                '<a class="uva-chip %s %s" href="%s"%s><span aria-hidden="true">%s</span>%s%s</a>',
                $aqui ? 'on' : '', $n ? 'hot' : '', esc_url( $url ), $aqui ? ' aria-current="page"' : '', esc_html( $ic ), esc_html( $rotulo ), $n ? '<em>' . (int) $n . '</em>' : ''
            );
        }
        echo '</nav>';
    }

    private function painel(): void {
        global $wpdb;
        $f     = self::filtros();
        $onde  = self::onde( $f );
        $t     = Univer_Espelho::tabela();
        $pg    = max( 1, absint( $_GET['pg'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$onde}" ); // phpcs:ignore WordPress.DB.PreparedSQL
        $lista = $wpdb->get_results( "SELECT * FROM {$t} WHERE {$onde} ORDER BY criada DESC, id LIMIT " . self::POR_PAG . ' OFFSET ' . ( $pg - 1 ) * self::POR_PAG ); // phpcs:ignore WordPress.DB.PreparedSQL
        $num   = self::numeros();
        $fmt   = static fn( $v ) => esc_html( number_format_i18n( (float) $v ) );
        ?>
    <section class="uva-stats uvh-stats">
        <div class="uva-s uva-s--nota">
            <div class="uva-nota"><b><?php echo esc_html( number_format_i18n( $num['media'], 1 ) ); ?></b><?php echo self::estrelas( (int) round( $num['media'] ) ); // phpcs:ignore ?><span><?php echo $fmt( $num['clientes'] ); ?> de clientes, na loja</span></div>
            <div class="uva-dist"><?php foreach ( $num['dist'] as $k => $v ) : ?><div><em><?php echo (int) $k; ?>★</em><span><i style="width:<?php echo $num['clientes'] ? esc_attr( (string) round( 100 * $v / $num['clientes'], 1 ) ) : 0; ?>%"></i></span><small><?php echo $fmt( $v ); ?></small></div><?php endforeach; ?></div>
        </div>
        <a class="uva-s <?php echo $num['pendentes'] ? 'alert' : ''; ?>" href="<?php echo esc_url( self::url( [ 'status' => 'pending' ] ) ); ?>"><b><?php echo $fmt( $num['pendentes'] ); ?></b><span>esperando decisão</span></a>
        <a class="uva-s <?php echo $num['baixas'] ? 'alert' : ''; ?>" href="<?php echo esc_url( self::url( [ 'nota' => 'baixa', 'tipo' => 'cliente' ] ) ); ?>"><b><?php echo $fmt( $num['baixas'] ); ?></b><span>notas 1 a 3 fora da loja</span></a>
        <a class="uva-s" href="<?php echo esc_url( self::url( [ 'status' => 'approved', 'selo' => 'sim' ] ) ); ?>"><b><?php echo $fmt( $num['verificadas'] ); ?></b><span>compra verificada</span></a>
        <a class="uva-s" href="<?php echo esc_url( self::url( [ 'status' => 'approved', 'midia' => 'sim' ] ) ); ?>"><b><?php echo $fmt( $num['midia'] ); ?></b><span>com foto ou vídeo<?php echo $num['falta_midia'] ? esc_html( ' · faltam contar ' . number_format_i18n( $num['falta_midia'] ) ) : ''; ?></span></a>
        <a class="uva-s" href="<?php echo esc_url( self::url( [ 'status' => 'approved', 'tipo' => 'ia' ] ) ); ?>"><b><?php echo $fmt( $num['ia'] ); ?></b><span>geradas por IA, fora da nota ao lado</span></a>
    </section>

    <form method="get" class="uvh-filtros" aria-label="Filtros">
        <input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
        <?php
        self::campo( 'status', 'Situação', [ '' => 'Todas', 'pending' => 'Pendente', 'approved' => 'Na loja', 'rejected' => 'Recusada', 'hidden' => 'Oculta' ], $f['status'] );
        self::campo( 'nota', 'Nota', [ '' => 'Todas', 'baixa' => '1 a 3', '5' => '5', '4' => '4', '3' => '3', '2' => '2', '1' => '1' ], $f['nota'] );
        self::campo( 'tipo', 'Escrita por', [ '' => 'Todos', 'cliente' => 'Cliente', 'ia' => 'IA' ], $f['tipo'] );
        self::campo( 'selo', 'Compra', [ '' => 'Todas', 'sim' => 'Verificada', 'nao' => 'Não verificada' ], $f['selo'] );
        self::campo( 'midia', 'Mídia', [ '' => 'Todas', 'sim' => 'Com foto ou vídeo' ], $f['midia'] );
        self::campo( 'resp', 'Resposta', [ '' => 'Todas', 'nao' => 'Sem resposta', 'sim' => 'Respondida' ], $f['resp'] );
        self::campo( 'escopo', 'Onde', [ 'loja' => 'Loja', 'curso' => 'Cursos', 'sem_produto' => 'Sem produto', 'todos' => 'Tudo' ], $f['escopo'] );
        ?>
        <label class="uvh-busca">Buscar<input type="search" name="s" value="<?php echo esc_attr( $f['s'] ); ?>" placeholder="cliente, e-mail, produto ou texto"></label>
        <button class="uva-b ok">Filtrar</button>
        <a class="uvh-limpar" href="<?php echo esc_url( self::url() ); ?>">Limpar</a>
    </form>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="uvh-f">
        <?php wp_nonce_field( 'univer_hub' ); ?><input type="hidden" name="action" value="univer_hub">
        <div class="uva-bulk" id="uvh-bulk">
            <label class="uva-ck"><input type="checkbox" id="uvh-todas"><span></span><b id="uvh-n">0</b> marcadas</label>
            <span style="flex:1"><?php echo $fmt( $total ); ?> <?php echo 1 === $total ? 'avaliação' : 'avaliações'; ?></span>
            <button class="uva-b ok" name="acao" value="aprovar">Aprovar</button>
            <select name="motivo" aria-label="Motivo da recusa"><option value="">motivo da recusa…</option><?php foreach ( self::MOTIVOS as $m ) : ?><option><?php echo esc_html( $m ); ?></option><?php endforeach; ?></select>
            <button class="uva-b no" name="acao" value="recusar">Recusar</button>
        </div>
        <?php
        if ( ! $lista ) {
            echo '<div class="uva-vazio"><div>★</div><b>Nada com esses filtros</b>Tire um filtro ou limpe a busca.</div>';
        }
        $com_midia = array_column( array_filter( $lista, static fn( $r ) => ! $r->ia && '0' !== $r->midia && in_array( $r->status, [ 'pending', 'approved', 'rejected' ], true ) ), 'id' );
        $detalhes  = Univer_Espelho::detalhes( array_merge( $com_midia, array_diff( array_column( array_filter( $lista, static fn( $r ) => $r->respondida ), 'id' ), $com_midia ) ) );
        $casos     = (array) get_option( 'univer_ponte_comando', [] );
        foreach ( $lista as $r ) {
            self::linha( $r, $detalhes[ $r->id ] ?? [], (int) ( $casos[ $r->id ]['caso'] ?? 0 ) );
        }
        ?>
    </form>
        <?php
        self::paginacao( $pg, (int) ceil( $total / self::POR_PAG ), $f );
        self::js();
    }

    private static function campo( string $nome, string $rotulo, array $opcoes, string $valor ): void {
        echo '<label>' . esc_html( $rotulo ) . '<select name="' . esc_attr( $nome ) . '">';
        foreach ( $opcoes as $v => $o ) {
            echo '<option value="' . esc_attr( (string) $v ) . '"' . selected( (string) $v, $valor, false ) . '>' . esc_html( (string) $o ) . '</option>';
        }
        echo '</select></label>';
    }

    private static function linha( object $r, array $d, int $caso ): void {
        $situacao = [ 'pending' => [ 'pendente', 'wait' ], 'approved' => [ 'na loja', 'ver' ], 'rejected' => [ 'recusada', 'risk' ], 'hidden' => [ 'oculta', 'risk' ], 'spam' => [ 'spam', 'risk' ] ][ $r->status ] ?? [ $r->status, 'wait' ];
        $origem   = [ 'widget' => 'página do produto ou painel', 'woo' => 'painel do cliente', 'ryviu_import' => 'importada do Ryviu', 'manual' => 'cadastrada no painel' ][ $r->origem ] ?? $r->origem;
        $produto  = $r->produto ? wc_get_product( (int) $r->produto ) : null;
        $img      = $produto ? (string) wp_get_attachment_image_url( (int) $produto->get_image_id(), 'woocommerce_thumbnail' ) : '';
        $baixa    = $r->nota >= 1 && $r->nota <= 3 && ! $r->ia;
        // O pedido só interessa onde há decisão a tomar; buscar em toda linha pesaria a tela.
        $pedido   = $produto && ( $baixa || 'pending' === $r->status ) ? Univer_Compra_Verificada::pedido_da_compra( $r->email, (int) $r->produto, (int) strtotime( $r->criada . ' UTC' ) ) : null;
        $resposta = $d['replies'][0] ?? null;
        $cid      = 'uvh-' . $r->id;
        ?>
        <article class="uva-row <?php echo $baixa ? 'low' : ''; ?>">
            <label class="uva-ck uva-ck--row"><input type="checkbox" class="uvh-cb" name="ids[]" value="<?php echo esc_attr( $r->id ); ?>" aria-label="Marcar avaliação de <?php echo esc_attr( $r->autor ?: 'cliente' ); ?>"><span></span></label>
            <div class="uva-img"><?php if ( $img ) : ?><img src="<?php echo esc_url( $img ); ?>" alt="" loading="lazy"><?php endif; ?></div>
            <div class="uva-c">
                <div class="uva-top"><?php echo self::estrelas( (int) $r->nota ); // phpcs:ignore ?><span class="uva-quem"><?php echo esc_html( $r->autor ?: 'Anônimo' ); ?></span><span class="uva-dot">·</span><span class="uva-qd"><?php echo esc_html( wp_date( 'd/m/Y', (int) strtotime( $r->criada . ' UTC' ) ) ); ?></span></div>
                <?php if ( $produto ) : ?><a class="uva-prod" href="<?php echo esc_url( $produto->get_permalink() . '#lz-avaliacoes' ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $r->produto_nome ); ?></a><?php else : ?><span class="uva-prod"><?php echo esc_html( $r->produto_nome ?: 'sem produto' ); ?></span><?php endif; ?>
                <?php if ( $r->titulo ) : ?><b class="uvh-titulo"><?php echo esc_html( $r->titulo ); ?></b><?php endif; ?>
                <div class="uva-txt <?php echo $r->texto ? '' : 'empty'; ?>"><?php echo $r->texto ? nl2br( esc_html( $r->texto ) ) : 'Sem comentário.'; ?></div>
                <?php self::midia( (array) ( $d['media'] ?? [] ) ); ?>
                <div class="uva-pills">
                    <span class="p <?php echo esc_attr( $situacao[1] ); ?>"><?php echo esc_html( $situacao[0] ); ?></span>
                    <?php if ( $r->ia ) : ?><span class="p auto">gerada por IA</span><?php endif; ?>
                    <?php if ( $r->verificada ) : ?><span class="p ver">compra verificada</span><?php endif; ?>
                    <?php if ( $pedido ) : ?><a class="p ped" href="<?php echo esc_url( $pedido->get_edit_order_url() ); ?>">pedido #<?php echo esc_html( $pedido->get_order_number() ); ?> · <?php echo esc_html( mb_strtolower( wc_get_order_status_name( $pedido->get_status() ) ) ); ?></a><?php endif; ?>
                    <?php if ( $caso && class_exists( 'UCS' ) ) : ?><a class="p ped" href="<?php echo esc_url( UCS::url( [ 'caso' => $caso ] ) ); ?>">caso #<?php echo (int) $caso; ?></a><?php endif; ?>
                    <span class="p sem"><?php echo esc_html( $origem ); ?></span>
                </div>
                <?php if ( $resposta ) : ?>
                    <div class="uva-reply"><span>Resposta da loja</span><?php echo nl2br( esc_html( (string) ( $resposta['body'] ?? '' ) ) ); ?></div>
                <?php elseif ( ! $r->ia ) : ?>
                    <details class="uva-resp" <?php echo $baixa && 'pending' === $r->status ? 'open' : ''; ?>>
                        <summary>Responder como equipe</summary>
                        <label class="screen-reader-text" for="<?php echo esc_attr( $cid ); ?>">Resposta</label>
                        <textarea id="<?php echo esc_attr( $cid ); ?>" rows="3" placeholder="Aparece embaixo da avaliação, para todos."></textarea>
                        <button class="uva-b ok" name="acao" value="responder" data-so="<?php echo esc_attr( $r->id ); ?>"><?php echo 'approved' === $r->status ? 'Enviar resposta' : 'Responder e publicar'; ?></button>
                    </details>
                <?php endif; ?>
            </div>
            <div class="uva-act">
                <?php if ( 'approved' !== $r->status ) : ?><button class="uva-b ok" name="acao" value="aprovar" data-so="<?php echo esc_attr( $r->id ); ?>">Aprovar</button><?php endif; ?>
                <?php if ( 'rejected' !== $r->status ) : ?>
                    <details class="uvh-recusa"><summary class="uva-b no">Recusar</summary>
                        <?php foreach ( self::MOTIVOS as $m ) : ?><button class="uva-b gh" name="acao" value="recusar" data-so="<?php echo esc_attr( $r->id ); ?>" data-motivo="<?php echo esc_attr( $m ); ?>"><?php echo esc_html( $m ); ?></button><?php endforeach; ?>
                    </details>
                <?php endif; ?>
                <?php if ( $baixa ) : ?><p class="uva-dest">Nota baixa honesta não se recusa: responda e publique.</p><?php endif; ?>
            </div>
        </article>
        <?php
    }

    private static function midia( array $midia ): void {
        if ( ! $midia ) {
            return;
        }
        echo '<div class="uvh-midia">';
        foreach ( $midia as $m ) {
            $video = 'video' === ( $m['type'] ?? '' );
            $url   = (string) ( $m['url'] ?? '' );
            $capa  = (string) ( $m['thumb_url'] ?? '' );
            printf(
                '<a href="%s" target="_blank" rel="noopener noreferrer" aria-label="%s">%s%s</a>',
                esc_url( $url ),
                $video ? 'Abrir vídeo' : 'Abrir foto',
                $video && '' === $capa ? '<video src="' . esc_url( $url ) . '#t=0.5" preload="metadata" muted playsinline></video>' : '<img src="' . esc_url( $capa ?: $url ) . '" alt="" loading="lazy">',
                $video ? '<i aria-hidden="true">▶</i>' : ''
            );
        }
        echo '</div>';
    }

    private static function paginacao( int $pg, int $paginas, array $f ): void {
        if ( $paginas < 2 ) {
            return;
        }
        $q    = array_filter( $f );
        $link = static fn( int $p, string $rotulo ) => '<a class="uva-chip" href="' . esc_url( self::url( $q + [ 'pg' => $p ] ) ) . '">' . esc_html( $rotulo ) . '</a>';
        echo '<nav class="uva-pag" aria-label="Páginas">';
        echo $pg > 1 ? $link( $pg - 1, '← Anterior' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '<span class="uva-chip on">' . esc_html( number_format_i18n( $pg ) . ' de ' . number_format_i18n( $paginas ) ) . '</span>';
        echo $pg < $paginas ? $link( $pg + 1, 'Próxima →' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '</nav>';
    }

    private static function estrelas( int $n ): string {
        $n = max( 0, min( 5, $n ) );
        return '<span class="uva-st" role="img" aria-label="' . $n . ' de 5 estrelas">' . str_repeat( '★', $n ) . '<i>' . str_repeat( '★', 5 - $n ) . '</i></span>';
    }

    private static function css(): void {
        ?>
<style>
.uvh-nav{margin:-8px 0 18px}
.uvh-stats{grid-template-columns:1.9fr repeat(5,1fr)}.uvh-stats .uva-s b{font-size:28px}.uvh-stats .uva-nota b{font-size:46px}
.uvh-filtros{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-bottom:14px}
.uvh-filtros label{display:flex;flex-direction:column;gap:4px;font-size:11.5px;color:var(--mut)}
.uvh-filtros select{min-width:104px;padding:6px 28px 6px 10px!important}
.uvh-busca{flex:1;min-width:220px}.uvh-busca input{width:100%;background:rgba(0,0,0,.35)!important;color:var(--cr)!important;border:1px solid var(--ln)!important;border-radius:10px!important;padding:6px 12px!important}
.uvh-limpar{padding:9px 4px;font-size:12.5px}
.uvh :is(a,button,select,input,summary,textarea):focus-visible{outline:2px solid var(--g2);outline-offset:2px}
.uvh-titulo{display:block;color:var(--cr);margin-bottom:2px}
.uvh-midia{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.uvh-midia a{position:relative;width:84px;height:84px;border-radius:10px;overflow:hidden;background:#1d1a16}
.uvh-midia img,.uvh-midia video{width:100%;height:100%;object-fit:cover;display:block}
.uvh-midia i{position:absolute;inset:0;margin:auto;width:30px;height:30px;border-radius:50%;display:grid;place-items:center;background:rgba(255,255,255,.92);color:#111;font-style:normal;font-size:11px;padding-left:2px}
.uvh-recusa summary{list-style:none;text-align:center}.uvh-recusa summary::-webkit-details-marker{display:none}
.uvh-recusa .uva-b.gh{margin-top:6px;white-space:normal;font-weight:400;text-align:left}
@media(max-width:1280px){.uvh-stats{grid-template-columns:repeat(3,1fr)}.uvh-stats .uva-s--nota{grid-column:1/-1}}
@media(max-width:700px){.uvh-stats{grid-template-columns:1fr 1fr}.uvh-filtros label{flex:1 1 40%}.uvh-filtros select{width:100%}.uva-bulk{flex-wrap:wrap}}
</style>
        <?php
    }

    private static function js(): void {
        ?>
<script>
(function(){
    var f=document.getElementById('uvh-f'), cbs=[].slice.call(f.querySelectorAll('.uvh-cb')), n=document.getElementById('uvh-n'), bulk=document.getElementById('uvh-bulk');
    function conta(){ var k=cbs.filter(function(c){return c.checked;}).length; n.textContent=k; bulk.classList.toggle('tem',k>0); cbs.forEach(function(c){c.closest('.uva-row').classList.toggle('sel',c.checked);}); }
    document.getElementById('uvh-todas').addEventListener('change',function(){ var v=this.checked; cbs.forEach(function(c){c.checked=v;}); conta(); });
    f.addEventListener('change',conta);
    f.addEventListener('submit',function(e){
        var b=e.submitter; if(!b) return;
        if(b.dataset.so){
            cbs.forEach(function(c){c.checked=c.value===b.dataset.so;});
            if(b.dataset.motivo) f.motivo.innerHTML='<option selected></option>', f.motivo.options[0].value=b.dataset.motivo;
            if(b.value==='responder') b.closest('details').querySelector('textarea').name='resposta';
        }
        setTimeout(function(){ [].forEach.call(f.querySelectorAll('button'),function(x){x.classList.add('busy');}); },0);
    });
    [].forEach.call(document.querySelectorAll('.uvh-midia img,.uvh-midia video'),function(m){ m.addEventListener('error',function(){ var a=m.closest('a'); a.replaceWith(Object.assign(document.createElement('span'),{className:'uva-qd',textContent:'arquivo indisponível'})); }); });
})();
</script>
        <?php
    }
}
