<?php

declare(strict_types=1);

namespace Erp\Domain\Cadastros;

use Erp\Core\DB;

/** Categorias de produto em árvore (pai › filha), usadas no cadastro, nos filtros e na importação. */
final class Categorias
{
    /**
     * Opções para <select> com o caminho completo ("Componentes › Colunas"), em ordem alfabética do caminho.
     * @return array<int,string>
     */
    public static function opcoes(bool $incluirInativas = false, ?int $sempreIncluir = null): array
    {
        $out = [];
        foreach (self::caminhos() as $id => $c) {
            if ($c['ativo'] || $incluirInativas || $id === $sempreIncluir) {
                $out[$id] = $c['caminho'] . ($c['ativo'] ? '' : ' (inativa)');
            }
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** A categoria e todas as suas descendentes (para filtrar a lista pela categoria-pai). @return list<int> */
    public static function comDescendentes(int $id): array
    {
        $filhos = [];
        foreach (DB::all('SELECT id, parent_id FROM categorias_produto') as $r) {
            $filhos[(int) $r['parent_id']][] = (int) $r['id'];
        }
        $out = [];
        $fila = [$id];
        while ($fila && count($out) < 1000) {
            $atual = array_shift($fila);
            if (in_array($atual, $out, true)) {
                continue;
            }
            $out[] = $atual;
            array_push($fila, ...($filhos[$atual] ?? []));
        }
        return $out;
    }

    /** Id da categoria ativa pelo nome ou pelo caminho ("Pai › Filha" ou "Pai > Filha"), sem diferenciar acentos e caixa. */
    public static function porNome(string $nome): ?int
    {
        $alvo = self::chave($nome);
        if ($alvo === '') {
            return null;
        }
        $achados = [];
        foreach (self::caminhos() as $id => $c) {
            if ($c['ativo'] && ($alvo === self::chave($c['caminho']) || $alvo === self::chave($c['nome']))) {
                $achados[] = $id;
            }
        }
        return count($achados) === 1 ? $achados[0] : null;
    }

    /** @return array<int,array{nome:string,caminho:string,ativo:bool}> */
    private static function caminhos(): array
    {
        $rows = [];
        foreach (DB::all('SELECT id, parent_id, nome, ativo FROM categorias_produto') as $r) {
            $rows[(int) $r['id']] = $r;
        }
        $out = [];
        foreach ($rows as $id => $r) {
            $partes = [(string) $r['nome']];
            $pai = $r['parent_id'] !== null ? (int) $r['parent_id'] : null;
            for ($i = 0; $pai !== null && isset($rows[$pai]) && $i < 10; $i++) {
                array_unshift($partes, (string) $rows[$pai]['nome']);
                $pai = $rows[$pai]['parent_id'] !== null ? (int) $rows[$pai]['parent_id'] : null;
            }
            $out[$id] = ['nome' => (string) $r['nome'], 'caminho' => implode(' › ', $partes), 'ativo' => (int) $r['ativo'] === 1];
        }
        return $out;
    }

    private static function chave(string $s): string
    {
        $s = str_replace(['›', '>', '/'], '|', mb_strtolower(trim($s)));
        $s = preg_replace('/\s*\|\s*/u', '|', $s) ?? $s;
        return \Erp\Core\Str::ascii(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }
}
