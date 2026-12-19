<?php

declare(strict_types=1);

namespace Erp\Http\Controladoria;

use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/**
 * Leitura dos filtros comuns dos relatórios da controladoria (período, empresa/filial, centro de custo e unidade).
 * Nada de SQL vindo da URL: tudo é validado contra listas conhecidas.
 */
final class Filtros
{
    public const PERIODOS = ['mes' => 'Mês', 'trimestre' => 'Trimestre', 'ano' => 'Ano', 'intervalo' => 'Intervalo'];
    public const MAX_MESES = 24;

    /**
     * @return array{tipo:string,de:string,ate:string,mes:string,tri:string,ano:string,rotulo:string,aviso:?string}
     */
    public static function periodo(Request $req, string $padrao = 'mes'): array
    {
        $tipo = $req->query('periodo', $padrao);
        $tipo = isset(self::PERIODOS[$tipo]) ? $tipo : $padrao;
        $hoje = date('Y-m-d');
        $mes = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $req->query('mes')) ? $req->query('mes') : substr($hoje, 0, 7);
        $ano = preg_match('/^20\d{2}$/', $req->query('ano')) ? $req->query('ano') : substr($hoje, 0, 4);
        $triAtual = substr($hoje, 0, 4) . '-' . (intdiv((int) substr($hoje, 5, 2) - 1, 3) + 1);
        $tri = preg_match('/^20\d{2}-[1-4]$/', $req->query('tri')) ? $req->query('tri') : $triAtual;
        $aviso = null;
        switch ($tipo) {
            case 'trimestre':
                [$a, $q] = array_map('intval', explode('-', $tri));
                $de = sprintf('%04d-%02d-01', $a, ($q - 1) * 3 + 1);
                $ate = date('Y-m-t', (int) strtotime(sprintf('%04d-%02d-01', $a, $q * 3)));
                $rotulo = $q . 'º trimestre de ' . $a;
                break;
            case 'ano':
                $de = $ano . '-01-01';
                $ate = $ano . '-12-31';
                $rotulo = 'Ano de ' . $ano;
                break;
            case 'intervalo':
                $de = self::data($req->query('de')) ?? substr($hoje, 0, 8) . '01';
                $ate = self::data($req->query('ate')) ?? date('Y-m-t');
                if ($ate < $de) {
                    [$de, $ate] = [$ate, $de];
                    $aviso = 'As datas estavam invertidas e foram trocadas.';
                }
                $limite = date('Y-m-t', (int) strtotime(substr($de, 0, 7) . '-01 +' . (self::MAX_MESES - 1) . ' months'));
                if ($ate > $limite) {
                    $ate = $limite;
                    $aviso = 'O intervalo foi limitado a ' . self::MAX_MESES . ' meses.';
                }
                $rotulo = d($de) . ' a ' . d($ate);
                break;
            default:
                $tipo = 'mes';
                $de = $mes . '-01';
                $ate = date('Y-m-t', (int) strtotime($de));
                $rotulo = ucfirst(mes_nome((int) substr($mes, 5, 2))) . ' de ' . substr($mes, 0, 4);
        }
        return ['tipo' => $tipo, 'de' => $de, 'ate' => $ate, 'mes' => $mes, 'tri' => $tri, 'ano' => $ano, 'rotulo' => $rotulo, 'aviso' => $aviso];
    }

    /**
     * Empresa (consolidado = todas as empresas do grupo a que o usuário tem acesso), centro de custo e unidade.
     * @return array{empresa_id:int,empresas:list<int>,cc:int,centros:?list<int>,unidade_id:int}
     */
    public static function escopo(Request $req): array
    {
        $acessiveis = self::empresas();
        $ids = array_map(static fn (array $e): int => (int) $e['id'], $acessiveis);
        $emp = (int) $req->query('empresa');
        $empresas = in_array($emp, $ids, true) ? [$emp] : $ids;
        $emp = in_array($emp, $ids, true) ? $emp : 0;
        $cc = (int) $req->query('cc');
        $validos = array_map(static fn (array $c): int => (int) $c['id'], self::centros());
        $cc = in_array($cc, $validos, true) ? $cc : 0;
        $un = (int) $req->query('unidade');
        $unidades = array_map(static fn (array $u): int => (int) $u['id'], Empresa::unidadesRateio());
        $un = in_array($un, $unidades, true) ? $un : 0;
        return ['empresa_id' => $emp, 'empresas' => $empresas ?: [Empresa::id()], 'cc' => $cc, 'centros' => $cc ? [$cc] : null, 'unidade_id' => $un];
    }

    /** Empresas e filiais do grupo da matriz ativa que o usuário pode acessar. @return list<array<string,mixed>> */
    public static function empresas(): array
    {
        $grupo = Empresa::grupo();
        return array_values(array_filter(Empresa::acessiveis(), static fn (array $e): bool => in_array((int) $e['id'], $grupo, true)));
    }

    /** Centros de custo visíveis ao usuário (gestor de área: os seus e descendentes), com nível. @return list<array<string,mixed>> */
    public static function centros(): array
    {
        $rows = DB::all('SELECT id, codigo, nome, analitico, ativo FROM centros_custo WHERE empresa_id = ? ORDER BY codigo', [Empresa::raiz()]);
        $perm = Auth::centrosPermitidos();
        $out = [];
        foreach ($rows as $r) {
            if ($perm !== null && !in_array((int) $r['id'], $perm, true)) {
                continue;
            }
            $r['nivel'] = substr_count((string) $r['codigo'], '.');
            $out[] = $r;
        }
        usort($out, static fn (array $a, array $b): int => strnatcmp((string) $a['codigo'], (string) $b['codigo']));
        return $out;
    }

    /** @return array<string,string> opções de select de centros com recuo pelo nível */
    public static function opcoesCentros(): array
    {
        $o = [];
        foreach (self::centros() as $c) {
            $o[(string) $c['id']] = str_repeat('  ', (int) $c['nivel']) . $c['codigo'] . ' ' . $c['nome'] . ((int) $c['ativo'] ? '' : ' (inativo)');
        }
        return $o;
    }

    public static function data(string $v): ?string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            return null;
        }
        return $v >= '2000-01-01' && $v <= '2100-12-31' ? $v : null;
    }

    /** Valor em centavos para CSV (sem separador de milhar, vírgula decimal: o Excel em pt-BR lê como número). */
    public static function csvMoney(?int $cents): string
    {
        return $cents === null ? '' : str_replace('.', ',', \Erp\Support\Dec::money($cents));
    }

    /** Percentual escala 4 para CSV. */
    public static function csvPct(?int $e4): string
    {
        return $e4 === null ? '' : str_replace('.', ',', \Erp\Support\Dec::fromScaled(\Erp\Support\Dec::mulDiv($e4, 1, 100), 2));
    }
}
