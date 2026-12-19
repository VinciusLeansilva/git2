<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Admin;

use Erp\Core\DB;
use Erp\Domain\Relatorios\Auditoria;
use Erp\Platform\Audit;
use Erp\Tests\Integration\ErpTestCase;

final class AuditoriaTest extends ErpTestCase
{
    /** Garante registros suficientes para vários blocos. */
    private static function encher(int $n): void
    {
        DB::tx(static function () use ($n): void {
            for ($i = 0; $i < $n; $i++) {
                Audit::record('teste_auditoria', (string) $i, 'EDITAR', ['valor' => $i], ['valor' => $i + 1], 'Carga do teste de auditoria');
            }
        });
    }

    public function testCadeiaIntegraEmBlocosERegistraAVerificacao(): void
    {
        self::encher(260);
        $r = Auditoria::verificar(100);
        self::assertTrue($r['ok']);
        self::assertSame($r['total'], $r['verificados']);
        $ultima = Auditoria::ultimaVerificacao();
        self::assertSame('VERIFICAR_CADEIA', $ultima['acao']);
        self::assertSame($r['verificados'], $ultima['dados']['verificados']);
    }

    public function testAdulteracaoApontaOPrimeiroRegistroCerto(): void
    {
        self::encher(250);
        $ids = array_map('intval', DB::col("SELECT id FROM audit_logs WHERE tabela = 'teste_auditoria' ORDER BY id DESC LIMIT 250"));
        $alvo = $ids[120];
        $original = DB::val('SELECT motivo FROM audit_logs WHERE id = ?', [$alvo]);
        DB::exec("UPDATE audit_logs SET motivo = 'adulterado direto no banco' WHERE id = ?", [$alvo]);
        try {
            $r = Auditoria::verificar(100);
            self::assertFalse($r['ok']);
            self::assertSame($alvo, $r['primeiro_erro']);
            self::assertStringContainsString('alterado', (string) $r['detalhe']);
            $row = DB::one('SELECT * FROM audit_logs WHERE id = ?', [$alvo]);
            self::assertFalse(Auditoria::seloRegistro($row));
        } finally {
            DB::exec('UPDATE audit_logs SET motivo = ? WHERE id = ?', [$original, $alvo]);
        }
        // O resultado divergente fica registrado na própria trilha (que continua íntegra depois de restaurada).
        self::assertSame(1, (int) DB::val("SELECT COUNT(*) FROM audit_logs WHERE acao = 'CADEIA_DIVERGENTE' AND registro_id = ?", [(string) $alvo]));
        self::assertTrue(Auditoria::verificar()['ok']);
    }

    public function testRemocaoDoUltimoRegistroEDetectada(): void
    {
        self::encher(3);
        $ultimo = DB::one('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 1');
        DB::exec('DELETE FROM audit_logs WHERE id = ?', [(int) $ultimo['id']]);
        try {
            $r = Auditoria::verificarBloco(1, 50000);
            self::assertFalse($r['ok']);
            self::assertSame((int) $ultimo['id'], $r['primeiro_erro']);
        } finally {
            DB::insert('audit_logs', $ultimo);
        }
        self::assertTrue(Auditoria::verificarBloco(1, 50000)['ok']);
    }

    public function testFiltrosDaBusca(): void
    {
        Audit::record('teste_filtro', 'R-77', 'CANCELAR', ['a' => 1], ['a' => 2], 'Motivo bem específico xyzzy');
        [$w, $p] = Auditoria::filtros(['tabela' => 'teste_filtro', 'registro' => 'R-77', 'acao' => 'cancelar', 'de' => date('d/m/Y'), 'ate' => date('Y-m-d'), 'q' => 'xyzzy', 'usuario_id' => (string) self::$admin]);
        self::assertSame(1, (int) DB::val('SELECT COUNT(*) FROM audit_logs a WHERE ' . $w, $p));
        [$w, $p] = Auditoria::filtros(['tabela' => "x' OR 1=1 --", 'acao' => 'DROP TABLE;', 'ip' => "1' or '1"]);
        self::assertSame('1 = 1', $w);
        self::assertSame([], $p);
    }
}
