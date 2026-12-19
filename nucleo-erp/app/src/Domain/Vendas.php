<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Notificacoes;
use Erp\Platform\Numeracao;
use Erp\Platform\Periodo;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Ciclo de vendas: orçamento → aprovado → faturado → entregue (ou cancelado/perdido).
 *
 * Faturar uma venda:
 * - baixa o estoque pelo custo médio (CMV);
 * - reconhece a receita (provisões de receita de mercadorias/serviços) e os impostos sobre a venda;
 * - provisiona CMV e comissões;
 * - gera os títulos a receber por parcela (na conta patrimonial "Clientes"), já liquidados
 *   quando a forma de pagamento é à vista (dinheiro, PIX).
 */
final class Vendas
{
    public const STATUS = [
        'ORCAMENTO' => 'Orçamento', 'APROVADO' => 'Aprovado', 'FATURADO' => 'Faturado',
        'ENTREGUE' => 'Entregue', 'CANCELADO' => 'Cancelado', 'PERDIDO' => 'Perdido',
    ];
    public const EDITAVEIS = ['ORCAMENTO', 'APROVADO'];

    /**
     * Calcula itens e totais (sem gravar). Usado pela tela (prévia) e por salvar().
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function calcular(array $d): array
    {
        [$calc, $erros] = self::apurar($d);
        if ($erros) {
            throw self::erroValidacao($erros);
        }
        return $calc;
    }

    /**
     * Prévia ao vivo da tela de proposta/pedido: totais, avisos (estoque, desconto acima do limite),
     * prazo em dias úteis com a previsão de entrega e o cronograma de pagamento por marcos.
     * Tolerante: itens com erro ficam de fora dos totais e voltam em "erros" (chave itens.N.campo).
     * @param array<string,mixed> $d mesmo formato de salvar()
     * @return array<string,mixed>
     */
    public static function previa(array $d, ?int $vendaId = null): array
    {
        $atual = $vendaId !== null ? self::buscar($vendaId) : null;
        [$calc, $erros] = self::apurar($d);
        $empresaId = $atual ? (int) $atual['empresa_id'] : Empresa::id();
        $deposito = isset($d['deposito_id']) && (int) $d['deposito_id'] > 0 ? (int) $d['deposito_id']
            : ($atual ? (int) $atual['deposito_id'] : Estoque::depositoPadrao($empresaId));
        $verCustos = Auth::can('produtos.ver_custos');

        // Estoque: o que este pedido já reservou (quando aprovado) volta a ficar disponível para ele mesmo.
        $proprio = [];
        if ($atual && $atual['status'] === 'APROVADO' && Settings::bool('vendas_reserva_estoque')) {
            foreach (DB::all('SELECT produto_id, SUM(quantidade) q FROM vendas_itens WHERE venda_id = ? GROUP BY produto_id', [(int) $atual['id']]) as $r) {
                $proprio[(int) $r['produto_id']] = Dec::milli((string) $r['q']);
            }
        }
        $pedido = [];
        foreach ($calc['itens'] as $it) {
            if ((int) $it['produto']['controla_estoque'] && $it['produto']['tipo'] === 'PRODUTO') {
                $pedido[$it['produto_id']] = ($pedido[$it['produto_id']] ?? 0) + $it['quantidade'];
            }
        }
        $saldos = [];
        foreach (array_keys($pedido) as $pid) {
            $s = Estoque::saldo($pid, $deposito);
            $saldos[$pid] = $s + ['livre' => $s['disponivel'] + ($proprio[$pid] ?? 0)];
        }
        $limite = Auth::descontoMaximoE4();
        $avisos = [];
        $itens = [];
        foreach ($calc['itens'] as $it) {
            $p = $it['produto'];
            $pid = $it['produto_id'];
            $aviso = null;
            if (isset($saldos[$pid]) && $pedido[$pid] > $saldos[$pid]['livre']) {
                $aviso = sprintf('Estoque insuficiente: %s %s disponíveis no depósito.', Dec::format(max(0, $saldos[$pid]['livre']), 3, 0), $p['unidade']);
                $avisos[] = ['tipo' => 'estoque', 'indice' => $it['indice'], 'texto' => sprintf('Item %d (%s): %s', $it['indice'] + 1, $p['codigo'], lcfirst($aviso))];
            }
            if ($limite !== null && !Auth::sistema() && $it['desconto_percentual'] > $limite) {
                $avisos[] = ['tipo' => 'desconto', 'indice' => $it['indice'], 'texto' => sprintf(
                    'Item %d: desconto de %s%% acima do seu limite de %s%%.', $it['indice'] + 1, Dec::format($it['desconto_percentual'], 4, 0, 2), Dec::format($limite, 4, 0, 2)
                )];
            }
            $custo = $verCustos && !self::sobEncomenda($p) ? Estoque::custoMedio($pid, $deposito) : null;
            $itens[] = [
                'indice' => $it['indice'], 'produto_id' => $pid, 'codigo' => $p['codigo'], 'descricao' => $it['descricao'], 'unidade' => $it['unidade'],
                'quantidade' => $it['quantidade'], 'preco_unitario' => $it['preco_unitario'], 'preco_tabela' => Precos::preco($p, $calc['tabela_preco_id'], $calc['data']),
                'desconto_percentual' => $it['desconto_percentual'], 'desconto_valor' => $it['desconto_valor'], 'bruto' => $it['bruto'], 'total' => $it['total'],
                'sob_encomenda' => self::sobEncomenda($p), 'controla_estoque' => (bool) (int) $p['controla_estoque'],
                'estoque' => isset($saldos[$pid]) ? $saldos[$pid]['livre'] : null, 'aviso' => $aviso, 'prazo_dias_uteis' => $it['prazo_dias_uteis'],
                'custo_unitario' => $custo, 'margem' => $custo !== null && $it['total'] > 0
                    ? Dec::mulDiv($it['total'] - Dec::lineTotal($it['quantidade'], $custo, 4), 1_000_000, $it['total']) : null,
            ];
        }
        if ($limite !== null && !Auth::sistema() && $calc['desconto_total_pct'] > $limite) {
            $avisos[] = ['tipo' => 'desconto', 'indice' => null, 'texto' => sprintf(
                'Desconto total de %s%% acima do seu limite de %s%%. Peça a um gerente para aplicar.', Dec::format($calc['desconto_total_pct'], 4, 0, 2), Dec::format($limite, 4, 0, 2)
            )];
        }
        $emissao = $atual ? (string) $atual['data_emissao'] : date('Y-m-d');
        $base = $atual && $atual['aprovado_em'] ? substr((string) $atual['aprovado_em'], 0, 10) : $emissao;
        $prazo = $calc['prazo_dias_uteis'];
        $previsao = $prazo !== null && $prazo > 0 ? self::adicionarDiasUteis($base, $prazo) : null;
        $plano = self::planoPagamento((array) ($d['parcelas'] ?? []), $calc['total'], $emissao, self::dataOuNull((string) ($d['previsao_entrega'] ?? '')) ?? $previsao, true);
        return [
            'ok' => true, 'itens' => $itens, 'erros' => $erros + $plano['erros'], 'avisos' => $avisos,
            'totais' => array_intersect_key($calc, array_flip(['subtotal', 'desconto_itens', 'desconto', 'frete', 'outras_despesas', 'total', 'desconto_total_pct'])),
            'limite_desconto' => $limite, 'prazo_dias_uteis' => $prazo, 'previsao_sugerida' => $previsao, 'base_prazo' => $base,
            'aprovado' => (bool) ($atual['aprovado_em'] ?? null),
            'parcelas' => array_map(static fn (array $l): array => array_intersect_key($l, array_flip(['descricao', 'gatilho', 'percentual', 'valor', 'vencimento', 'forma_pagamento_id'])), $plano['linhas']),
            'parcelas_soma' => $plano['soma'],
        ];
    }

    /**
     * Venda para leitura (ficha, impressão) com a mesma regra de acesso de travar(), sem bloquear a linha.
     * @return array<string,mixed>
     */
    public static function buscar(int $id): array
    {
        $v = DB::one('SELECT * FROM vendas WHERE id = ?', [$id]);
        if (!$v) {
            throw new HttpException(404, 'Venda não encontrada.');
        }
        if (!self::podeVer($v)) {
            throw new HttpException(403, 'Você não tem acesso a esta venda: seu perfil vê apenas as propostas e pedidos em que você é o vendedor.');
        }
        return $v;
    }

    /** O usuário pode ver esta venda? (empresa acessível e, sem "vendas.todas", só as próprias). @param array<string,mixed> $v */
    public static function podeVer(array $v): bool
    {
        if (Auth::sistema() || Auth::isAdmin()) {
            return true;
        }
        $empresas = array_map(static fn (array $e): int => (int) $e['id'], Empresa::acessiveis());
        if (!in_array((int) $v['empresa_id'], $empresas, true)) {
            return false;
        }
        return Auth::can('vendas.todas') || Auth::can('pdv.gerenciar') || (Auth::check() && (int) $v['vendedor_id'] === Auth::id());
    }

    /** Item sob encomenda (molde, estampo, dispositivo, peça usinada, serviço): sem estoque, fabricado por ordem de produção. @param array<string,mixed> $produto */
    public static function sobEncomenda(array $produto): bool
    {
        return !(int) ($produto['controla_estoque'] ?? 0);
    }

    /**
     * Resultado (margem) da venda: CMV real quando faturada, custo médio atual quando ainda não.
     * Itens sob encomenda sem custo apurado pela produção ficam "pendentes" e não entram na margem.
     * @param array<string,mixed> $v linha de vendas
     * @param list<array<string,mixed>> $itens vendas_itens com controla_estoque, produto_comissao e produto_tipo
     * @return array<string,mixed>
     */
    public static function resultado(array $v, array $itens): array
    {
        $faturada = in_array($v['status'], ['FATURADO', 'ENTREGUE'], true);
        $total = Dec::cents((string) $v['total']);
        $pctVendedor = $v['vendedor_id'] ? DB::val('SELECT comissao_percentual FROM usuarios WHERE id = ?', [(int) $v['vendedor_id']]) : null;
        $custo = 0;
        $comissao = 0;
        $pendentes = 0;
        $receitaConhecida = 0;
        $porItem = [];
        foreach ($itens as $it) {
            $q = Dec::milli((string) $it['quantidade']);
            $itTotal = Dec::cents((string) $it['total']);
            $sob = !(int) $it['controla_estoque'];
            if ($it['custo_unitario'] !== null) {
                $cu = Dec::e4((string) $it['custo_unitario']);
            } elseif ($sob) {
                $cu = null;
            } else {
                $cu = $faturada ? 0 : Estoque::custoMedio((int) $it['produto_id'], (int) $v['deposito_id']);
            }
            $pct = $it['produto_comissao'] !== null ? Dec::e4((string) $it['produto_comissao']) : ($pctVendedor !== null ? Dec::e4((string) $pctVendedor) : 0);
            $comissao += Dec::percentOf($itTotal, $pct);
            if ($cu === null) {
                $pendentes++;
                $porItem[(int) $it['id']] = null;
                continue;
            }
            $ci = Dec::lineTotal($q, $cu, 4);
            $custo += $ci;
            $receitaConhecida += $itTotal;
            $porItem[(int) $it['id']] = ['custo' => $ci, 'margem' => $itTotal > 0 ? Dec::mulDiv($itTotal - $ci, 1_000_000, $itTotal) : null];
        }
        if ($faturada) {
            $comissao = Dec::cents((string) $v['comissao_valor']);
        }
        $impostos = $faturada ? Dec::cents((string) $v['impostos']) : Dec::percentOf($total, Dec::e4(Settings::get('vendas_aliquota_impostos', '0')));
        $lucro = $total - $impostos - $custo - $comissao;
        return [
            'faturada' => $faturada, 'custo' => $custo, 'impostos' => $impostos, 'comissao' => $comissao, 'pendentes' => $pendentes,
            'lucro' => $pendentes ? null : $lucro, 'margem' => !$pendentes && $total > 0 ? Dec::mulDiv($lucro, 1_000_000, $total) : null,
            'margem_conhecida' => $receitaConhecida > 0 ? Dec::mulDiv($receitaConhecida - $custo, 1_000_000, $receitaConhecida) : null,
            'itens' => $porItem,
        ];
    }

    /** Soma dias úteis (sem sábados, domingos e feriados nacionais) a uma data. */
    public static function adicionarDiasUteis(string $data, int $dias): string
    {
        $d = new \DateTimeImmutable(substr($data, 0, 10));
        for ($n = 0; $n < max(0, $dias);) {
            $d = $d->modify('+1 day');
            if ((int) $d->format('N') < 6 && !isset(self::feriados((int) $d->format('Y'))[$d->format('Y-m-d')])) {
                $n++;
            }
        }
        return $d->format('Y-m-d');
    }

    /**
     * Feriados nacionais (data => nome), incluindo Carnaval e Corpus Christi, em que a indústria costuma parar.
     * @return array<string,string>
     */
    public static function feriados(int $ano): array
    {
        static $cache = [];
        if (isset($cache[$ano])) {
            return $cache[$ano];
        }
        // Páscoa pelo algoritmo de Meeus/Jones/Butcher (aritmética inteira).
        $a = $ano % 19;
        $b = intdiv($ano, 100);
        $c = $ano % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $pascoa = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $ano, intdiv($h + $l - 7 * $m + 114, 31), ($h + $l - 7 * $m + 114) % 31 + 1));
        $f = [];
        foreach (['01-01' => 'Confraternização universal', '04-21' => 'Tiradentes', '05-01' => 'Dia do Trabalho', '09-07' => 'Independência',
            '10-12' => 'Nossa Senhora Aparecida', '11-02' => 'Finados', '11-15' => 'Proclamação da República', '11-20' => 'Consciência Negra',
            '12-25' => 'Natal'] as $md => $nome) {
            $f["$ano-$md"] = $nome;
        }
        foreach ([-48 => 'Carnaval', -47 => 'Carnaval', -2 => 'Sexta-feira Santa', 60 => 'Corpus Christi'] as $off => $nome) {
            $f[$pascoa->modify(($off >= 0 ? '+' : '') . $off . ' days')->format('Y-m-d')] = $nome;
        }
        return $cache[$ano] = $f;
    }

    /** Gatilhos dos marcos de pagamento (cronograma de projetos sob encomenda). */
    public const GATILHOS = ['PEDIDO' => 'Na aprovação do pedido', 'TRY_OUT' => 'No try-out', 'ENTREGA' => 'Na entrega', 'DATA' => 'Em data definida'];

    /**
     * Valida e completa o cronograma de pagamento: percentuais (soma 100%) viram valores exatos;
     * sem percentuais, a soma dos valores precisa fechar com o total. Vencimento vazio segue o gatilho
     * (pedido = emissão; try-out e entrega = previsão de entrega).
     * @param list<array<string,mixed>> $entrada linhas {descricao?, gatilho?, percentual?, valor?, forma_pagamento_id, vencimento?}
     * @return array{linhas:list<array<string,mixed>>,erros:array<string,string>,soma:int}
     */
    public static function planoPagamento(array $entrada, int $total, string $emissao, ?string $previsao, bool $tolerante = false): array
    {
        $erros = [];
        $linhas = [];
        foreach (array_values($entrada) as $i => $p) {
            if (!is_array($p)) {
                continue;
            }
            $k = "parcelas.$i.";
            $forma = (int) ($p['forma_pagamento_id'] ?? 0);
            $pctIn = trim((string) ($p['percentual'] ?? ''));
            $valIn = $p['valor'] ?? null;
            if ($forma <= 0 && $pctIn === '' && ($valIn === null || $valIn === '' || $valIn === 0)) {
                continue;
            }
            $n = count($linhas) + 1;
            $gat = in_array($p['gatilho'] ?? null, array_keys(self::GATILHOS), true) ? (string) $p['gatilho'] : null;
            if ($forma <= 0 || !DB::val('SELECT 1 FROM formas_pagamento WHERE id = ? AND ativo = 1', [$forma])) {
                $erros[$k . 'forma_pagamento_id'] = sprintf('Parcela %d: escolha a forma de pagamento.', $n);
            }
            $pct = null;
            if ($pctIn !== '') {
                $pct = Dec::parse($pctIn, 4);
                if ($pct === null || $pct <= 0 || $pct > 1_000_000) {
                    $erros[$k . 'percentual'] = sprintf('Parcela %d: percentual inválido (entre 0,01%% e 100%%).', $n);
                    $pct = null;
                }
            }
            $valor = is_int($valIn) ? $valIn : (($valIn !== null && trim((string) $valIn) !== '') ? Dec::parse((string) $valIn, 2) : null);
            if ($valor !== null && $valor <= 0) {
                $valor = null;
            }
            if ($pct === null && $valor === null && !isset($erros[$k . 'percentual'])) {
                $erros[$k . 'valor'] = sprintf('Parcela %d: informe o percentual ou o valor.', $n);
            }
            $venc = trim((string) ($p['vencimento'] ?? ''));
            if ($venc !== '') {
                $venc = self::dataOuNull($venc);
                if ($venc === null) {
                    $erros[$k . 'vencimento'] = sprintf('Parcela %d: data inválida.', $n);
                } elseif ($venc < $emissao) {
                    $erros[$k . 'vencimento'] = sprintf('Parcela %d: vencimento anterior à emissão (%s).', $n, date('d/m/Y', (int) strtotime($emissao)));
                }
            } else {
                $venc = match ($gat) {
                    'PEDIDO' => $emissao,
                    'TRY_OUT', 'ENTREGA' => $previsao ?? $emissao,
                    'DATA' => null,
                    default => date('Y-m-d'),
                };
                if ($venc === null) {
                    $erros[$k . 'vencimento'] = sprintf('Parcela %d: informe a data de vencimento.', $n);
                }
            }
            $linhas[] = [
                'numero' => $n, 'descricao' => mb_substr(trim((string) ($p['descricao'] ?? '')), 0, 120) ?: ($gat !== null ? self::GATILHOS[$gat] : null),
                'gatilho' => $gat, 'percentual' => $pct, 'valor' => $valor, 'forma_pagamento_id' => $forma, 'vencimento' => $venc,
            ];
        }
        $soma = 0;
        if ($linhas) {
            $todosPct = !in_array(null, array_column($linhas, 'percentual'), true);
            if ($todosPct) {
                $somaPct = array_sum(array_column($linhas, 'percentual'));
                if ($somaPct !== 1_000_000) {
                    $erros['parcelas'] = sprintf('Os percentuais do cronograma somam %s%%; devem somar 100%%.', Dec::format($somaPct, 4, 0, 2));
                } elseif ($total > 0) {
                    foreach (Dec::allocate($total, array_column($linhas, 'percentual')) as $j => $v) {
                        $linhas[$j]['valor'] = $v;
                    }
                }
            } else {
                foreach ($linhas as $j => $l) {
                    if ($l['valor'] === null && $l['percentual'] !== null) {
                        $linhas[$j]['valor'] = Dec::percentOf($total, $l['percentual']);
                    }
                }
            }
            $soma = array_sum(array_map(static fn (array $l): int => (int) $l['valor'], $linhas));
            if (!isset($erros['parcelas']) && $soma !== $total && !array_filter(array_keys($erros), static fn (string $e): bool => str_ends_with($e, '.valor'))) {
                $erros['parcelas'] = sprintf('A soma das parcelas (R$ %s) difere do total (R$ %s).', Dec::format($soma, 2), Dec::format($total, 2));
            }
        }
        if ($erros && !$tolerante) {
            throw self::erroValidacao($erros);
        }
        return ['linhas' => $linhas, 'erros' => $erros, 'soma' => $soma];
    }

    /**
     * Apura itens e totais sem lançar exceção: devolve [cálculo, erros por campo].
     * @param array<string,mixed> $d
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private static function apurar(array $d): array
    {
        $tabela = isset($d['tabela_preco_id']) && (int) $d['tabela_preco_id'] > 0 ? (int) $d['tabela_preco_id'] : null;
        $data = self::dataOuNull((string) ($d['data_emissao'] ?? '')) ?? date('Y-m-d');
        $erros = [];
        $itens = [];
        $subtotal = 0;
        $descItens = 0;
        $prazoMax = null;
        foreach (array_values((array) ($d['itens'] ?? [])) as $i => $it) {
            if (!is_array($it)) {
                continue;
            }
            $pid = (int) ($it['produto_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $k = "itens.$i.";
            $n = $i + 1;
            $p = DB::one('SELECT p.*, COALESCE(u.fracionavel, 1) AS fracionavel FROM produtos p LEFT JOIN unidades_medida u ON u.sigla = p.unidade WHERE p.id = ?', [$pid]);
            if (!$p) {
                $erros[$k . 'produto_id'] = sprintf('Item %d: produto não encontrado.', $n);
                continue;
            }
            if (!(int) $p['ativo']) {
                $erros[$k . 'produto_id'] = sprintf('Item %d: o produto "%s" está inativo.', $n, $p['nome']);
                continue;
            }
            $qIn = $it['quantidade'] ?? null;
            $qtd = is_int($qIn) ? $qIn : (Dec::parse((string) ($qIn ?? ''), 3) ?? 0);
            if ($qtd <= 0) {
                $erros[$k . 'quantidade'] = sprintf('Item %d (%s): informe a quantidade.', $n, $p['codigo']);
                continue;
            }
            if (!(int) $p['fracionavel'] && $qtd % 1000 !== 0) {
                $erros[$k . 'quantidade'] = sprintf('Item %d (%s): a unidade %s não aceita fração.', $n, $p['codigo'], $p['unidade']);
                continue;
            }
            $precoIn = $it['preco_unitario'] ?? null;
            $preco = null;
            if (is_int($precoIn)) {
                $preco = $precoIn;
            } elseif ($precoIn !== null && trim((string) $precoIn) !== '') {
                $preco = Dec::parse((string) $precoIn, 2);
                if ($preco === null) {
                    $erros[$k . 'preco_unitario'] = sprintf('Item %d (%s): preço inválido.', $n, $p['codigo']);
                    continue;
                }
            }
            $preco ??= Precos::preco($p, $tabela, $data);
            if ($preco < 0) {
                $erros[$k . 'preco_unitario'] = sprintf('Item %d (%s): preço inválido.', $n, $p['codigo']);
                continue;
            }
            $bruto = Dec::lineTotal($qtd, $preco);
            $dv = $it['desconto_valor'] ?? null;
            $dp = $it['desconto_percentual'] ?? null;
            $dv = is_int($dv) ? $dv : (($dv !== null && trim((string) $dv) !== '') ? Dec::parse((string) $dv, 2) : 0);
            $dp = is_int($dp) ? $dp : (($dp !== null && trim((string) $dp) !== '') ? Dec::parse((string) $dp, 4) : 0);
            if ($dv === null || $dp === null || $dp < 0 || $dp > 1_000_000 || $dv < 0 || $dv > $bruto) {
                $erros[$k . 'desconto'] = sprintf('Item %d (%s): desconto inválido (de 0 a 100%% do valor do item).', $n, $p['codigo']);
                continue;
            }
            if ($dv > 0) {
                $desc = $dv;
                $dp = $bruto > 0 ? Dec::mulDiv($desc, 1_000_000, $bruto) : 0;
            } else {
                $desc = Dec::percentOf($bruto, $dp);
            }
            $prazo = null;
            $pzIn = trim((string) ($it['prazo_dias_uteis'] ?? ''));
            if ($pzIn !== '') {
                if (!ctype_digit($pzIn) || (int) $pzIn > 720) {
                    $erros[$k . 'prazo_dias_uteis'] = sprintf('Item %d (%s): prazo em dias úteis (0 a 720).', $n, $p['codigo']);
                    continue;
                }
                $prazo = (int) $pzIn;
                $prazoMax = max($prazoMax ?? 0, $prazo);
            }
            $esp = trim(str_replace("\r\n", "\n", (string) ($it['especificacao'] ?? '')));
            $itens[] = [
                'indice' => $i,
                'item_id' => isset($it['id']) && (int) $it['id'] > 0 ? (int) $it['id'] : null,
                'produto_id' => $pid,
                'produto' => $p,
                'descricao' => mb_substr(trim((string) ($it['descricao'] ?? '')) ?: (string) $p['nome'], 0, 160),
                'especificacao' => $esp !== '' ? mb_substr($esp, 0, 5000) : null,
                'prazo_dias_uteis' => $prazo,
                'unidade' => (string) $p['unidade'],
                'quantidade' => $qtd,
                'preco_unitario' => $preco,
                'desconto_percentual' => $dp,
                'desconto_valor' => $desc,
                'bruto' => $bruto,
                'total' => $bruto - $desc,
            ];
            $subtotal += $bruto;
            $descItens += $desc;
        }
        $liquidoItens = $subtotal - $descItens;
        $num = static function (string $campo, int $escala, string $rotulo) use ($d, &$erros): int {
            $v = $d[$campo] ?? null;
            if (is_int($v)) {
                return $v;
            }
            if ($v === null || trim((string) $v) === '') {
                return 0;
            }
            $n = Dec::parse((string) $v, $escala);
            if ($n === null || $n < 0) {
                $erros[$campo] = $rotulo . ' inválido.';
                return 0;
            }
            return $n;
        };
        $desconto = $num('desconto', 2, 'Desconto');
        $descPct = $num('desconto_percentual', 4, 'Percentual de desconto');
        if ($desconto <= 0 && $descPct > 0) {
            $desconto = Dec::percentOf($liquidoItens, min($descPct, 1_000_000));
        }
        if ($desconto > $liquidoItens && $liquidoItens > 0 && !isset($erros['desconto']) && !array_filter(array_keys($erros), static fn (string $k): bool => str_starts_with($k, 'itens.'))) {
            $erros['desconto'] = sprintf('Desconto geral (R$ %s) maior que o valor dos itens (R$ %s).', Dec::format($desconto, 2), Dec::format($liquidoItens, 2));
        }
        $desconto = max(0, min($desconto, $liquidoItens));
        $frete = $num('frete', 2, 'Frete');
        $outras = $num('outras_despesas', 2, 'Valor de outras despesas');
        $descTotal = $descItens + $desconto;
        return [[
            'itens' => $itens,
            'subtotal' => $subtotal,
            'desconto_itens' => $descItens,
            'desconto' => $desconto,
            'frete' => $frete,
            'outras_despesas' => $outras,
            'total' => $liquidoItens - $desconto + $frete + $outras,
            'desconto_total_pct' => $subtotal > 0 ? Dec::mulDiv($descTotal, 1_000_000, $subtotal) : 0,
            'prazo_dias_uteis' => $prazoMax,
            'tabela_preco_id' => $tabela,
            'data' => $data,
        ], $erros];
    }

    /** @param array<string,string> $erros */
    private static function erroValidacao(array $erros): ValidationException
    {
        $primeiro = (string) reset($erros);
        foreach ($erros as $k => $msg) {
            if (str_starts_with((string) $k, 'itens.') && !isset($erros['itens'])) {
                $erros['itens'] = $msg;
            }
        }
        $outros = count(array_filter(array_keys($erros), static fn ($k): bool => $k !== 'itens')) - 1;
        return new ValidationException($erros, $primeiro . ($outros > 0 ? sprintf(' (e mais %d %s)', $outros, $outros === 1 ? 'erro' : 'erros') : ''));
    }

    private static function dataOuNull(string $v): ?string
    {
        try {
            return trim($v) === '' ? null : self::data($v, '_');
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Cria ou altera um orçamento/pedido.
     * @param array<string,mixed> $d tipo (ORCAMENTO|PEDIDO), cliente_id, cliente_nome, cliente_documento, vendedor_id,
     *   deposito_id, tabela_preco_id, data_emissao, validade, previsao_entrega, desconto, desconto_percentual, frete,
     *   outras_despesas, condicao_pagamento, observacoes, observacoes_internas, oportunidade_id, itens[], parcelas[],
     *   referencia_cliente; exigir_cliente (bool) torna o cliente obrigatório também em pedidos — proposta sempre exige.
     *   Item: id (para alterar no lugar), produto_id, descricao, especificacao, prazo_dias_uteis, quantidade, preco_unitario,
     *   desconto_valor | desconto_percentual. Parcela (marco): descricao, gatilho, percentual | valor, forma_pagamento_id, vencimento.
     *   Erros voltam todos juntos numa ValidationException com chaves por campo (itens.N.campo, parcelas.N.campo).
     */
    public static function salvar(?int $id, array $d, ?int $versao = null): int
    {
        return DB::tx(static function () use ($id, $d, $versao): int {
            $atual = null;
            if ($id !== null) {
                $atual = self::travar($id);
                if ($versao !== null && (int) $atual['versao'] !== $versao) {
                    throw new HttpException(409, 'Esta venda foi alterada por outra pessoa. Recarregue a página e refaça a alteração.');
                }
                if (!in_array($atual['status'], self::EDITAVEIS, true)) {
                    throw ValidationException::one('status', 'Vendas faturadas, canceladas ou perdidas não podem ser alteradas.');
                }
            }
            $empresaId = $atual ? (int) $atual['empresa_id'] : Empresa::id();
            // Todos os erros de uma vez (itens, desconto, cabeçalho e cronograma), cada um na chave do seu campo.
            [$calc, $erros] = self::apurar($d);
            $errosItens = $erros !== [];
            if (!$calc['itens'] && !$errosItens) {
                $erros['itens'] = 'Adicione ao menos um item.';
            }
            $erros += self::errosDesconto($calc);
            $cliente = isset($d['cliente_id']) && (int) $d['cliente_id'] > 0 ? (int) $d['cliente_id'] : null;
            $tipo = in_array($d['tipo'] ?? null, ['ORCAMENTO', 'PEDIDO', 'PDV'], true) ? (string) $d['tipo'] : 'ORCAMENTO';
            if ($cliente !== null) {
                $c = DB::one('SELECT id, ativo, nome FROM parceiros WHERE id = ?', [$cliente]);
                if (!$c) {
                    $erros['cliente_id'] = 'Cliente não encontrado.';
                } elseif (!(int) $c['ativo'] && (int) ($atual['cliente_id'] ?? 0) !== $cliente) {
                    $erros['cliente_id'] = 'O cliente "' . $c['nome'] . '" está inativo.';
                }
            } elseif ((($atual['tipo'] ?? $tipo) === 'ORCAMENTO' || !empty($d['exigir_cliente'])) && trim((string) ($d['cliente_nome'] ?? '')) === '') {
                $erros['cliente_id'] = 'Informe o cliente: escolha um cadastrado ou digite o nome.';
            }
            $deposito = isset($d['deposito_id']) && (int) $d['deposito_id'] > 0 ? (int) $d['deposito_id'] : ($atual ? (int) $atual['deposito_id'] : Estoque::depositoPadrao($empresaId));
            if ((int) DB::val('SELECT empresa_id FROM depositos WHERE id = ?', [$deposito]) !== $empresaId) {
                $erros['deposito_id'] = 'Depósito inválido para esta empresa.';
            }
            $tabela = isset($d['tabela_preco_id']) && (int) $d['tabela_preco_id'] > 0 ? (int) $d['tabela_preco_id'] : null;
            if ($tabela !== null && !DB::val('SELECT 1 FROM tabelas_preco WHERE id = ?', [$tabela])) {
                $erros['tabela_preco_id'] = 'Tabela de preço não encontrada.';
            }
            $vendedor = isset($d['vendedor_id']) && (int) $d['vendedor_id'] > 0 ? (int) $d['vendedor_id'] : ($atual['vendedor_id'] ?? Auth::id());
            if (!Auth::can('vendas.todas') && !Auth::sistema() && $vendedor !== Auth::id() && ($atual === null || (int) $atual['vendedor_id'] !== $vendedor)) {
                $vendedor = Auth::id();
            }
            // Vendedores fictícios da demonstração ficam inativos (não acessam o sistema), mas assinam as vendas de exemplo.
            if ($vendedor !== null && $vendedor !== (int) ($atual['vendedor_id'] ?? 0) && empty($d['demo'])
                && !DB::val('SELECT 1 FROM usuarios WHERE id = ? AND ativo = 1', [$vendedor])) {
                $erros['vendedor_id'] = 'Vendedor inválido ou inativo.';
            }
            $emissao = self::data((string) ($d['data_emissao'] ?? ($atual['data_emissao'] ?? date('Y-m-d'))), 'data_emissao');
            $validade = $atual['validade'] ?? date('Y-m-d', (int) strtotime($emissao . ' +' . max(1, Settings::int('vendas_validade_orcamento_dias', 15)) . ' days'));
            if (!empty($d['validade'])) {
                $validade = self::dataOuNull((string) $d['validade']);
                if ($validade === null || $validade < $emissao) {
                    $erros['validade'] = $validade === null ? 'Data inválida.' : 'A validade não pode ser anterior à emissão.';
                }
            }
            // Prazo em dias úteis: a previsão conta a partir da aprovação do pedido (ou da emissão, enquanto proposta).
            $prazo = $calc['prazo_dias_uteis'];
            $base = !empty($atual['aprovado_em']) ? substr((string) $atual['aprovado_em'], 0, 10) : ($atual === null && $tipo !== 'ORCAMENTO' ? date('Y-m-d') : $emissao);
            $previsao = $prazo ? self::adicionarDiasUteis($base, $prazo) : null;
            if (!empty($d['previsao_entrega'])) {
                $previsao = self::dataOuNull((string) $d['previsao_entrega']);
                if ($previsao === null || $previsao < $emissao) {
                    $erros['previsao_entrega'] = $previsao === null ? 'Data inválida.' : 'A previsão de entrega não pode ser anterior à emissão.';
                }
            }
            $plano = [];
            if (!empty($d['parcelas']) && is_array($d['parcelas'])) {
                $r = self::planoPagamento($d['parcelas'], $calc['total'], $emissao, $previsao, true);
                // Com item inválido o total está incompleto: a conferência da soma fica para depois da correção.
                $erros += $errosItens ? array_diff_key($r['erros'], ['parcelas' => true]) : $r['erros'];
                $plano = $r['linhas'];
            }
            $ref = mb_substr(trim((string) ($d['referencia_cliente'] ?? ($atual['referencia_cliente'] ?? ''))), 0, 60);
            if ($erros) {
                throw self::erroValidacao($erros);
            }
            $cab = [
                'empresa_id' => $empresaId,
                'tipo' => $atual['tipo'] ?? $tipo,
                'cliente_id' => $cliente,
                'cliente_nome' => $cliente === null ? (mb_substr(trim((string) ($d['cliente_nome'] ?? '')), 0, 160) ?: null) : null,
                'cliente_documento' => isset($d['cliente_documento']) && preg_replace('/\D/', '', (string) $d['cliente_documento']) !== '' ? substr((string) preg_replace('/\D/', '', (string) $d['cliente_documento']), 0, 14) : null,
                'referencia_cliente' => $ref !== '' ? $ref : null,
                'vendedor_id' => $vendedor,
                'deposito_id' => $deposito,
                'tabela_preco_id' => $tabela,
                'oportunidade_id' => isset($d['oportunidade_id']) && (int) $d['oportunidade_id'] > 0 ? (int) $d['oportunidade_id'] : ($atual['oportunidade_id'] ?? null),
                'caixa_id' => isset($d['caixa_id']) && (int) $d['caixa_id'] > 0 ? (int) $d['caixa_id'] : ($atual['caixa_id'] ?? null),
                'data_emissao' => $emissao,
                'validade' => $validade,
                'previsao_entrega' => $previsao,
                'prazo_dias_uteis' => $prazo,
                'subtotal' => Dec::money($calc['subtotal']),
                'desconto_itens' => Dec::money($calc['desconto_itens']),
                'desconto' => Dec::money($calc['desconto']),
                'frete' => Dec::money($calc['frete']),
                'outras_despesas' => Dec::money($calc['outras_despesas']),
                'total' => Dec::money($calc['total']),
                'condicao_pagamento' => isset($d['condicao_pagamento']) ? (mb_substr(trim((string) $d['condicao_pagamento']), 0, 120) ?: null) : ($atual['condicao_pagamento'] ?? null),
                'observacoes' => isset($d['observacoes']) ? (trim((string) $d['observacoes']) ?: null) : ($atual['observacoes'] ?? null),
                'observacoes_internas' => isset($d['observacoes_internas']) ? (trim((string) $d['observacoes_internas']) ?: null) : ($atual['observacoes_internas'] ?? null),
                'demo' => (int) (bool) ($d['demo'] ?? ($atual['demo'] ?? 0)),
            ];

            if ($atual === null) {
                $cab['numero'] = Numeracao::proximo('VENDA', $empresaId);
                $cab['status'] = $tipo === 'ORCAMENTO' ? 'ORCAMENTO' : 'APROVADO';
                $cab['aprovado_em'] = $cab['status'] === 'APROVADO' ? DB::now() : null;
                $cab['token_publico'] = bin2hex(random_bytes(16));
                $cab['criado_por'] = Auth::id();
                $id = DB::insert('vendas', $cab);
                $acao = 'CRIAR';
            } else {
                self::liberarReservas($atual);
                $cab['atualizado_em'] = DB::now();
                $cab['atualizado_por'] = Auth::id();
                $cab['versao'] = (int) $atual['versao'] + 1;
                DB::update('vendas', $cab, 'id = ?', [$id]);
                DB::exec('DELETE FROM vendas_parcelas WHERE venda_id = ? AND lancamento_id IS NULL', [$id]);
                $acao = 'EDITAR';
            }
            self::gravarItens($id, $calc['itens'], $atual !== null);
            if ($plano) {
                self::gravarPlano($id, $plano);
            }
            $venda = self::travar($id);
            if ($venda['status'] === 'APROVADO') {
                self::reservar($venda);
            }
            Audit::record('vendas', $id, $acao, $atual ? self::resumoAuditoria($atual) : null, self::resumoAuditoria($venda) + ['itens' => count($calc['itens'])], null, $empresaId);
            return $id;
        });
    }

    public static function aprovar(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $v = self::travar($id);
            if ($v['status'] !== 'ORCAMENTO') {
                throw ValidationException::one('status', 'Somente orçamentos podem ser aprovados.');
            }
            $prev = self::previsaoNaAprovacao($v);
            DB::update('vendas', ['status' => 'APROVADO', 'aprovado_em' => DB::now(), 'previsao_entrega' => $prev, 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1], 'id = ?', [$id]);
            self::reservar(self::travar($id));
            Audit::record('vendas', $id, 'APROVAR', ['status' => 'ORCAMENTO', 'previsao_entrega' => $v['previsao_entrega']], ['status' => 'APROVADO', 'previsao_entrega' => $prev], null, (int) $v['empresa_id']);
            self::avancarOportunidade($v, 'GANHA');
        });
    }

    /** Aprovação pelo cliente no link público do orçamento. */
    public static function aprovarPublico(string $token, string $ip, string $nome): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new HttpException(404, 'Orçamento não encontrado.');
        }
        $nome = trim($nome);
        if (mb_strlen($nome) < 3) {
            throw ValidationException::one('nome', 'Informe seu nome para registrar a aprovação.');
        }
        return DB::tx(static function () use ($token, $ip, $nome): array {
            $v = DB::one('SELECT * FROM vendas WHERE token_publico = ? FOR UPDATE', [$token]);
            if (!$v) {
                throw new HttpException(404, 'Orçamento não encontrado.');
            }
            if ($v['status'] !== 'ORCAMENTO') {
                throw ValidationException::one('status', 'Este orçamento já foi respondido.');
            }
            if ($v['validade'] !== null && (string) $v['validade'] < date('Y-m-d')) {
                throw ValidationException::one('validade', 'Este orçamento expirou em ' . date('d/m/Y', (int) strtotime((string) $v['validade'])) . '. Peça ao vendedor uma nova proposta.');
            }
            DB::update('vendas', [
                'status' => 'APROVADO', 'aprovado_cliente_em' => DB::now(), 'aprovado_cliente_ip' => mb_substr($ip, 0, 45),
                'aprovado_em' => DB::now(), 'previsao_entrega' => self::previsaoNaAprovacao($v), 'versao' => (int) $v['versao'] + 1,
            ], 'id = ?', [(int) $v['id']]);
            self::reservar(DB::one('SELECT * FROM vendas WHERE id = ?', [(int) $v['id']]));
            Audit::record('vendas', (int) $v['id'], 'APROVAR_CLIENTE', ['status' => 'ORCAMENTO'], ['status' => 'APROVADO', 'aprovado_por_nome' => mb_substr($nome, 0, 120)], 'Aprovado pelo cliente no link público', (int) $v['empresa_id']);
            if ($v['vendedor_id']) {
                Notificacoes::enviar(
                    (int) $v['vendedor_id'], 'venda', 'Orçamento #' . $v['numero'] . ' aprovado pelo cliente!',
                    $nome . ' aprovou a proposta de R$ ' . Dec::format(Dec::cents((string) $v['total']), 2) . '. Fature o pedido.',
                    '/vendas/' . $v['id'], 'venda-aprov-' . $v['id'], (int) $v['empresa_id']
                );
            }
            self::avancarOportunidade($v, 'GANHA');
            return $v;
        });
    }

    /**
     * Fatura a venda.
     * @param array<string,mixed> $pag parcelas [{forma_pagamento_id, valor (centavos), vencimento?, parcelas?}], data?, caixa_id?
     * @return array<string,mixed> resumo
     */
    public static function faturar(int $id, array $pag = []): array
    {
        return DB::tx(static function () use ($id, $pag): array {
            $v = self::travar($id);
            if (!in_array($v['status'], ['ORCAMENTO', 'APROVADO'], true)) {
                throw ValidationException::one('status', 'Esta venda não pode ser faturada (situação: ' . self::STATUS[$v['status']] . ').');
            }
            $empresaId = (int) $v['empresa_id'];
            $data = self::data((string) ($pag['data'] ?? date('Y-m-d')), 'data');
            if ($data > date('Y-m-d')) {
                throw ValidationException::one('data', 'A data de faturamento não pode estar no futuro.');
            }
            Periodo::assertAberto($data, $empresaId, 'data', 'Data de faturamento');
            $total = Dec::cents((string) $v['total']);
            if ($total <= 0) {
                throw ValidationException::one('total', 'Venda sem valor não pode ser faturada.');
            }
            $itens = DB::all('SELECT vi.*, p.tipo AS produto_tipo, p.controla_estoque, p.comissao_percentual AS produto_comissao, p.nome AS produto_nome
                              FROM vendas_itens vi JOIN produtos p ON p.id = vi.produto_id WHERE vi.venda_id = ? ORDER BY vi.ordem, vi.id', [$id]);
            if (!$itens) {
                throw ValidationException::one('itens', 'Venda sem itens.');
            }
            $cliente = $v['cliente_id'] ? DB::one('SELECT * FROM parceiros WHERE id = ?', [(int) $v['cliente_id']]) : null;

            // Plano de pagamento
            $parcelas = self::montarParcelas($v, $pag['parcelas'] ?? null, $data);
            // Crédito concedido pela própria loja (boleto, crediário, cheque) exige cliente e respeita o limite.
            // Cartões são recebíveis da credenciadora: não há risco de crédito do cliente.
            $aPrazo = 0;
            foreach ($parcelas as $p) {
                if (!(int) $p['forma']['liquidacao_imediata'] && !in_array($p['forma']['tipo'], ['CARTAO_CREDITO', 'CARTAO_DEBITO'], true)) {
                    $aPrazo += $p['valor'];
                }
            }
            if ($cliente === null && $aPrazo > 0) {
                throw ValidationException::one('cliente_id', 'Venda a prazo (boleto, crediário ou cheque) exige cliente identificado.');
            }
            if ($cliente && $cliente['limite_credito'] !== null && $aPrazo > 0) {
                $limite = Dec::cents((string) $cliente['limite_credito']);
                $emAberto = Dec::cents((string) DB::val(
                    "SELECT COALESCE(SUM(valor_total - valor_liquidado), 0) FROM lancamentos WHERE parceiro_id = ? AND tipo = 'RECEBER'
                     AND status IN ('ABERTO','PARCIAL') AND sinal = 1 AND estornado = 0",
                    [(int) $cliente['id']]
                ));
                if ($emAberto + $aPrazo > $limite && !Auth::can('financeiro.lancar')) {
                    throw ValidationException::one('cliente_id', sprintf(
                        'Limite de crédito do cliente excedido: limite R$ %s, em aberto R$ %s, esta venda a prazo R$ %s. Peça liberação ao financeiro.',
                        Dec::format($limite, 2), Dec::format($emAberto, 2), Dec::format($aPrazo, 2)
                    ));
                }
            }

            self::liberarReservas($v);

            // Estoque e CMV
            $cmv = 0;
            $doc = 'Venda #' . $v['numero'];
            $totalProdutos = 0;
            $totalServicos = 0;
            $comissao = 0;
            $pctVendedor = $v['vendedor_id'] ? DB::val('SELECT comissao_percentual FROM usuarios WHERE id = ?', [(int) $v['vendedor_id']]) : null;
            foreach ($itens as $it) {
                $itTotal = Dec::cents((string) $it['total']);
                if ($it['produto_tipo'] === 'SERVICO') {
                    $totalServicos += $itTotal;
                } else {
                    $totalProdutos += $itTotal;
                }
                $mov = Estoque::movimentar((int) $it['produto_id'], (int) $v['deposito_id'], -Dec::milli((string) $it['quantidade']), 'SAIDA', null, 'VENDA', $id, $doc, null, $data . ' ' . date('H:i:s'));
                if ($mov !== null) {
                    $cmv += $mov['custo_total'];
                    DB::exec('UPDATE vendas_itens SET custo_unitario = ? WHERE id = ?', [Dec::fromE4($mov['custo_unitario']), (int) $it['id']]);
                }
                $pct = $it['produto_comissao'] !== null ? Dec::e4((string) $it['produto_comissao']) : ($pctVendedor !== null ? Dec::e4((string) $pctVendedor) : 0);
                $comissao += Dec::percentOf($itTotal, $pct);
            }
            // Desconto geral, frete e outras despesas proporcionais entre mercadorias e serviços.
            if ($totalProdutos + $totalServicos > 0) {
                [$recProd, $recServ] = array_values(Dec::allocate($total, [$totalProdutos, $totalServicos]));
            } else {
                [$recProd, $recServ] = [$total, 0];
            }
            $impostos = Dec::percentOf($total, Dec::e4(Settings::get('vendas_aliquota_impostos', '0')));

            $cc = self::centroCusto($v);
            $rateio = $cc ? [['centro_custo_id' => $cc, 'percentual' => 1_000_000]] : [];
            $prov = static function (string $papel, string $natureza, int $valor, string $rotulo) use ($empresaId, $v, $id, $data, $rateio, $doc): void {
                if ($valor <= 0) {
                    return;
                }
                Titulos::criar([
                    'empresa_id' => $empresaId, 'tipo' => 'PROVISAO', 'natureza' => $natureza,
                    'descricao' => $rotulo . ' — ' . $doc, 'plano_conta_id' => PlanoContas::papel($papel, $empresaId),
                    'valor_total' => $valor, 'data_competencia' => $data, 'parceiro_id' => $v['cliente_id'],
                    'documento' => 'V' . $v['numero'], 'origem' => 'VENDA', 'origem_id' => $id, 'rateio' => $rateio, 'demo' => (int) $v['demo'],
                ], false);
            };
            $prov('receita_vendas', 'C', $recProd, 'Receita de mercadorias');
            $prov('receita_servicos', 'C', $recServ, 'Receita de serviços');
            $prov('impostos_vendas', 'D', $impostos, 'Impostos sobre a venda');
            $prov('cmv', 'D', $cmv, 'CMV');
            $prov('comissoes', 'D', $comissao, 'Comissão');

            // Títulos a receber
            DB::exec('DELETE FROM vendas_parcelas WHERE venda_id = ? AND lancamento_id IS NULL', [$id]);
            $contaClientes = PlanoContas::papel('clientes', $empresaId);
            $caixaConta = $v['caixa_id'] ? (int) DB::val('SELECT conta_financeira_id FROM caixas WHERE id = ?', [(int) $v['caixa_id']]) : null;
            $titulos = [];
            $n = count($parcelas);
            $nomeCliente = $cliente['nome'] ?? ($v['cliente_nome'] ?: 'Consumidor final');
            foreach ($parcelas as $i => $p) {
                $f = $p['forma'];
                $imediata = (int) $f['liquidacao_imediata'] === 1;
                $conta = ($f['tipo'] === 'DINHEIRO' && $caixaConta) ? $caixaConta : ($f['conta_financeira_id'] !== null ? (int) $f['conta_financeira_id'] : $caixaConta);
                $liquidar = null;
                if ($imediata) {
                    if (!$conta) {
                        throw ValidationException::one('parcelas', 'Defina a conta financeira da forma de pagamento "' . $f['nome'] . '" (Cadastros › Formas de pagamento).');
                    }
                    $liquidar = [
                        'data_pagamento' => $data, 'conta_financeira_id' => $conta, 'forma_pagamento_id' => (int) $f['id'],
                        'taxa' => Titulos::taxaSugerida((int) $f['id'], $p['valor']), 'observacao' => 'Recebido no ato da venda',
                    ];
                }
                $tid = Titulos::criar([
                    'empresa_id' => $empresaId, 'tipo' => 'RECEBER',
                    'descricao' => sprintf('%s — %s%s', $doc, $nomeCliente, $n > 1 ? sprintf(' (%d/%d)', $i + 1, $n) : ''),
                    'plano_conta_id' => $contaClientes, 'valor_total' => $p['valor'], 'data_competencia' => $data, 'data_emissao' => $data,
                    'data_vencimento' => $imediata ? $data : $p['vencimento'], 'parceiro_id' => $v['cliente_id'],
                    'conta_financeira_id' => $conta, 'forma_pagamento_id' => (int) $f['id'], 'documento' => 'V' . $v['numero'],
                    'parcela' => $i + 1, 'parcelas' => $n, 'origem' => 'VENDA', 'origem_id' => $id, 'rateio' => $rateio,
                    'liquidar' => $liquidar, 'demo' => (int) $v['demo'],
                ], false);
                DB::insert('vendas_parcelas', [
                    'venda_id' => $id, 'numero' => $i + 1, 'forma_pagamento_id' => (int) $f['id'],
                    'vencimento' => $imediata ? $data : $p['vencimento'], 'valor' => Dec::money($p['valor']), 'lancamento_id' => $tid,
                ]);
                $titulos[] = $tid;
            }

            DB::update('vendas', [
                'status' => 'FATURADO', 'data_faturamento' => $data . ' ' . date('H:i:s'), 'custo_total' => Dec::money($cmv),
                'impostos' => Dec::money($impostos), 'comissao_valor' => Dec::money($comissao),
                'troco' => Dec::money(max(0, (int) ($pag['troco'] ?? 0))),
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1,
            ], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'FATURAR', ['status' => $v['status']], [
                'status' => 'FATURADO', 'total' => $v['total'], 'cmv' => Dec::money($cmv), 'impostos' => Dec::money($impostos),
                'comissao' => Dec::money($comissao), 'titulos' => $titulos,
            ], null, $empresaId);
            self::avancarOportunidade($v, 'GANHA');
            return ['venda_id' => $id, 'titulos' => $titulos, 'cmv' => $cmv, 'impostos' => $impostos, 'comissao' => $comissao, 'total' => $total,
                'lucro_bruto' => $total - $impostos - $cmv - $comissao];
        });
    }

    public static function entregar(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $v = self::travar($id);
            if ($v['status'] !== 'FATURADO') {
                throw ValidationException::one('status', 'Somente vendas faturadas podem ser marcadas como entregues.');
            }
            DB::update('vendas', ['status' => 'ENTREGUE', 'entregue_em' => DB::now(), 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'ENTREGAR', ['status' => 'FATURADO'], ['status' => 'ENTREGUE'], null, (int) $v['empresa_id']);
        });
    }

    /** Orçamento não convertido (registra o motivo para análise de perdas). */
    public static function perder(int $id, string $motivo): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::one('motivo', 'Informe o motivo da perda (ex.: preço, prazo, concorrente).');
        }
        DB::tx(static function () use ($id, $motivo): void {
            $v = self::travar($id);
            if (!in_array($v['status'], ['ORCAMENTO', 'APROVADO'], true)) {
                throw ValidationException::one('status', 'Somente orçamentos e pedidos não faturados podem ser marcados como perdidos.');
            }
            self::liberarReservas($v);
            DB::update('vendas', ['status' => 'PERDIDO', 'motivo_perda' => mb_substr($motivo, 0, 255), 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'PERDER', ['status' => $v['status']], ['status' => 'PERDIDO'], $motivo, (int) $v['empresa_id']);
            self::avancarOportunidade($v, 'PERDIDA', $motivo);
        });
    }

    /**
     * Cancela a venda. Faturada: devolve o estoque, estorna receitas/CMV/impostos/comissões e
     * os recebimentos (o dinheiro sai da conta), desde que não haja NF-e autorizada.
     */
    public static function cancelar(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $v = self::travar($id);
            if (in_array($v['status'], ['CANCELADO', 'PERDIDO'], true)) {
                throw ValidationException::one('status', 'Esta venda já está encerrada.');
            }
            $empresaId = (int) $v['empresa_id'];
            if (in_array($v['status'], ['FATURADO', 'ENTREGUE'], true)) {
                $nfe = DB::val("SELECT numero FROM nfes WHERE venda_id = ? AND status = 'AUTORIZADA' LIMIT 1", [$id]);
                if ($nfe) {
                    throw ValidationException::one('status', 'A NF-e nº ' . $nfe . ' desta venda está autorizada. Cancele a nota (ou emita a nota de devolução) antes de cancelar a venda.');
                }
                $data = Periodo::dataEstorno($empresaId);
                // Recebimentos e títulos
                foreach (DB::all("SELECT id FROM lancamentos WHERE origem = 'VENDA' AND origem_id = ? AND tipo = 'RECEBER' AND sinal = 1", [$id]) as $t) {
                    foreach (DB::col('SELECT id FROM lancamentos_liquidacoes WHERE lancamento_id = ? AND sinal = 1 AND estornada = 0', [(int) $t['id']]) as $liq) {
                        Titulos::estornarBaixa((int) $liq, 'Cancelamento da venda: ' . $motivo);
                    }
                }
                foreach (DB::all("SELECT id, data_competencia FROM lancamentos WHERE origem = 'VENDA' AND origem_id = ? AND sinal = 1 AND estornado = 0 AND status <> 'CANCELADO'", [$id]) as $t) {
                    if (Periodo::aberto((string) $t['data_competencia'], $empresaId)) {
                        Titulos::cancelar((int) $t['id'], 'Cancelamento da venda: ' . $motivo, true);
                    } else {
                        Titulos::estornar((int) $t['id'], 'Cancelamento da venda: ' . $motivo, $data, true);
                    }
                }
                // Estoque
                foreach (DB::col("SELECT id FROM estoque_movimentos WHERE origem = 'VENDA' AND origem_id = ? AND tipo = 'SAIDA' AND estorno_de_id IS NULL", [$id]) as $mov) {
                    if (!DB::val('SELECT 1 FROM estoque_movimentos WHERE estorno_de_id = ?', [$mov])) {
                        Estoque::estornar((int) $mov, 'Cancelamento da venda #' . $v['numero'] . ': ' . $motivo);
                    }
                }
            } else {
                self::liberarReservas($v);
            }
            DB::update('vendas', [
                'status' => 'CANCELADO', 'motivo_cancelamento' => $motivo, 'cancelado_em' => DB::now(), 'cancelado_por' => Auth::id(),
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $v['versao'] + 1,
            ], 'id = ?', [$id]);
            Audit::record('vendas', $id, 'CANCELAR', ['status' => $v['status']], ['status' => 'CANCELADO'], $motivo, $empresaId);
        });
    }

    /** Copia a venda como novo orçamento, com preços atuais. */
    public static function duplicar(int $id): int
    {
        $v = DB::one('SELECT * FROM vendas WHERE id = ?', [$id]);
        if (!$v) {
            throw new HttpException(404, 'Venda não encontrada.');
        }
        if (!self::podeVer($v)) {
            throw new HttpException(403, 'Você não tem acesso a esta venda.');
        }
        $itens = DB::all('SELECT produto_id, descricao, especificacao, prazo_dias_uteis, quantidade, desconto_percentual FROM vendas_itens WHERE venda_id = ? ORDER BY ordem, id', [$id]);
        // Marcos em percentual são copiados (os valores e as datas são recalculados para a nova proposta).
        $marcos = DB::all('SELECT descricao, gatilho, percentual, forma_pagamento_id FROM vendas_parcelas WHERE venda_id = ? AND percentual IS NOT NULL ORDER BY numero', [$id]);
        return self::salvar(null, [
            'tipo' => 'ORCAMENTO', 'cliente_id' => $v['cliente_id'], 'cliente_nome' => $v['cliente_nome'], 'tabela_preco_id' => $v['tabela_preco_id'],
            'deposito_id' => $v['deposito_id'], 'condicao_pagamento' => $v['condicao_pagamento'], 'observacoes' => $v['observacoes'],
            'referencia_cliente' => $v['referencia_cliente'],
            'itens' => array_map(static fn (array $i): array => [
                'produto_id' => (int) $i['produto_id'], 'descricao' => $i['descricao'], 'especificacao' => $i['especificacao'],
                'prazo_dias_uteis' => $i['prazo_dias_uteis'] !== null ? (string) $i['prazo_dias_uteis'] : '',
                'quantidade' => Dec::milli((string) $i['quantidade']), 'desconto_percentual' => Dec::e4((string) $i['desconto_percentual']),
            ], $itens),
            'parcelas' => array_map(static fn (array $m): array => [
                'descricao' => $m['descricao'], 'gatilho' => $m['gatilho'] === 'DATA' ? null : $m['gatilho'], 'percentual' => Dec::format(Dec::e4((string) $m['percentual']), 4, 0),
                'forma_pagamento_id' => (int) $m['forma_pagamento_id'],
            ], array_values(array_filter($marcos, static fn (array $m): bool => $m['gatilho'] !== 'DATA'))),
        ]);
    }

    /** @return array<string,mixed> */
    public static function travar(int $id): array
    {
        $v = DB::one('SELECT * FROM vendas WHERE id = ? FOR UPDATE', [$id]);
        if (!$v) {
            throw new HttpException(404, 'Venda não encontrada.');
        }
        if (!Auth::sistema() && !Auth::isAdmin()) {
            $ok = false;
            foreach (Empresa::acessiveis() as $e) {
                if ((int) $e['id'] === (int) $v['empresa_id']) {
                    $ok = true;
                }
            }
            if (!$ok || (!Auth::can('vendas.todas') && Auth::check() && (int) $v['vendedor_id'] !== Auth::id() && !Auth::can('pdv.gerenciar'))) {
                throw new HttpException(403, 'Você não tem acesso a esta venda.');
            }
        }
        return $v;
    }

    /**
     * Valida o plano de pagamento informado (ou o gravado) e completa vencimentos.
     * @return list<array{forma:array<string,mixed>,valor:int,vencimento:string}>
     */
    private static function montarParcelas(array $v, ?array $entrada, string $data): array
    {
        $total = Dec::cents((string) $v['total']);
        if ($entrada === null || !$entrada) {
            $entrada = array_map(static fn (array $p): array => [
                'forma_pagamento_id' => (int) $p['forma_pagamento_id'], 'valor' => Dec::cents((string) $p['valor']), 'vencimento' => (string) $p['vencimento'],
            ], DB::all('SELECT * FROM vendas_parcelas WHERE venda_id = ? ORDER BY numero', [(int) $v['id']]));
        }
        if (!$entrada) {
            throw ValidationException::one('parcelas', 'Informe a forma de pagamento.');
        }
        $out = [];
        foreach ($entrada as $i => $p) {
            $f = DB::one('SELECT * FROM formas_pagamento WHERE id = ? AND ativo = 1', [(int) ($p['forma_pagamento_id'] ?? 0)]);
            if (!$f) {
                throw ValidationException::one('parcelas', sprintf('Pagamento %d: escolha a forma de pagamento.', $i + 1));
            }
            $valor = is_int($p['valor'] ?? null) ? (int) $p['valor'] : (Dec::parse((string) ($p['valor'] ?? ''), 2) ?? 0);
            if ($valor <= 0) {
                throw ValidationException::one('parcelas', sprintf('Pagamento %d: informe o valor.', $i + 1));
            }
            $qtd = max(1, min((int) $f['parcelas_max'], (int) ($p['parcelas'] ?? 1)));
            if ($qtd > 1 && empty($p['vencimento'])) {
                // Divide em parcelas mensais (cartão parcelado, crediário).
                $partes = Dec::allocate($valor, array_fill(0, $qtd, 1));
                foreach ($partes as $k => $parte) {
                    $dias = (int) $f['prazo_recebimento_dias'] + $k * max(1, (int) $f['intervalo_dias']);
                    if ((int) $f['prazo_recebimento_dias'] === 0 && !(int) $f['liquidacao_imediata']) {
                        $dias = ($k + 1) * max(1, (int) $f['intervalo_dias']);
                    }
                    $out[] = ['forma' => $f, 'valor' => $parte, 'vencimento' => date('Y-m-d', (int) strtotime("$data +$dias days"))];
                }
                continue;
            }
            $venc = !empty($p['vencimento']) ? self::data((string) $p['vencimento'], 'parcelas') : date('Y-m-d', (int) strtotime($data . ' +' . (int) $f['prazo_recebimento_dias'] . ' days'));
            if (!(int) $f['liquidacao_imediata'] && $venc < $data) {
                throw ValidationException::one('parcelas', sprintf('Pagamento %d: vencimento anterior à venda.', $i + 1));
            }
            $out[] = ['forma' => $f, 'valor' => $valor, 'vencimento' => $venc];
        }
        $soma = array_sum(array_map(static fn (array $p): int => $p['valor'], $out));
        if ($soma !== $total) {
            throw ValidationException::one('parcelas', sprintf('A soma dos pagamentos (R$ %s) difere do total da venda (R$ %s).', Dec::format($soma, 2), Dec::format($total, 2)));
        }
        return $out;
    }

    /**
     * Grava os itens. Na edição, atualiza as linhas existentes pelo id (as ordens de produção apontam para
     * vendas_itens.id), insere as novas e remove as que saíram — exceto as vinculadas a uma OP.
     * @param list<array<string,mixed>> $itens
     */
    private static function gravarItens(int $id, array $itens, bool $edicao): void
    {
        $existentes = [];
        if ($edicao) {
            foreach (DB::all('SELECT id, produto_id, descricao FROM vendas_itens WHERE venda_id = ?', [$id]) as $r) {
                $existentes[(int) $r['id']] = $r;
            }
        }
        $ops = $existentes ? self::ordensDosItens(array_keys($existentes)) : [];
        $mantidos = [];
        foreach ($itens as $ordem => $it) {
            $linha = [
                'ordem' => $ordem, 'produto_id' => $it['produto_id'], 'descricao' => $it['descricao'], 'especificacao' => $it['especificacao'],
                'prazo_dias_uteis' => $it['prazo_dias_uteis'], 'unidade' => $it['unidade'], 'quantidade' => Dec::qty($it['quantidade']),
                'preco_unitario' => Dec::money($it['preco_unitario']), 'desconto_percentual' => Dec::fromE4($it['desconto_percentual']),
                'desconto_valor' => Dec::money($it['desconto_valor']), 'total' => Dec::money($it['total']),
            ];
            $iid = $it['item_id'];
            if ($iid !== null && isset($existentes[$iid]) && !isset($mantidos[$iid])) {
                if (isset($ops[$iid]) && (int) $existentes[$iid]['produto_id'] !== $it['produto_id']) {
                    throw ValidationException::one('itens.' . $it['indice'] . '.produto_id', sprintf(
                        'Item %d: já existe a OP nº %s para "%s"; o produto não pode ser trocado.', $it['indice'] + 1, $ops[$iid], $existentes[$iid]['descricao']
                    ));
                }
                DB::update('vendas_itens', $linha, 'id = ? AND venda_id = ?', [$iid, $id]);
                $mantidos[$iid] = true;
            } else {
                DB::insert('vendas_itens', ['venda_id' => $id] + $linha);
            }
        }
        foreach (array_diff_key($existentes, $mantidos) as $iid => $r) {
            if (isset($ops[$iid])) {
                throw ValidationException::one('itens', sprintf(
                    '"%s" tem a ordem de produção nº %s e não pode sair do pedido. Ajuste a quantidade ou cancele a OP antes.', $r['descricao'], $ops[$iid]
                ));
            }
            DB::exec('DELETE FROM vendas_itens WHERE id = ? AND venda_id = ?', [$iid, $id]);
        }
    }

    /**
     * Ordens de produção ligadas aos itens (item => número da OP). Vazio enquanto o módulo de produção não estiver instalado.
     * @param list<int> $itemIds
     * @return array<int,string>
     */
    public static function ordensDosItens(array $itemIds): array
    {
        static $temProducao = null;
        $temProducao ??= (bool) DB::val("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'producao_ordens'");
        if (!$temProducao || !$itemIds) {
            return [];
        }
        $out = [];
        foreach (DB::all('SELECT venda_item_id, numero FROM producao_ordens WHERE venda_item_id IN (' . DB::in($itemIds) . ') ORDER BY id', array_values($itemIds)) as $r) {
            $out[(int) $r['venda_item_id']] = isset($out[(int) $r['venda_item_id']]) ? $out[(int) $r['venda_item_id']] . ', ' . $r['numero'] : (string) $r['numero'];
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $linhas já validadas por planoPagamento() */
    private static function gravarPlano(int $id, array $linhas): void
    {
        foreach ($linhas as $l) {
            DB::insert('vendas_parcelas', [
                'venda_id' => $id, 'numero' => $l['numero'], 'descricao' => $l['descricao'], 'gatilho' => $l['gatilho'],
                'percentual' => $l['percentual'] !== null ? Dec::fromE4($l['percentual']) : null, 'forma_pagamento_id' => $l['forma_pagamento_id'],
                'vencimento' => $l['vencimento'], 'valor' => Dec::money((int) $l['valor']),
            ]);
        }
    }

    /**
     * Limite de desconto do usuário: vale para cada item e para o desconto total da venda.
     * @param array<string,mixed> $calc
     * @return array<string,string> erros por campo (itens.N.desconto, desconto)
     */
    private static function errosDesconto(array $calc): array
    {
        $max = Auth::descontoMaximoE4();
        if ($max === null || Auth::sistema()) {
            return [];
        }
        $erros = [];
        foreach ($calc['itens'] as $it) {
            if ($it['desconto_percentual'] > $max) {
                $erros['itens.' . $it['indice'] . '.desconto'] = sprintf(
                    'Item %d (%s): desconto de %s%% acima do seu limite (%s%%). Peça a um gerente para aplicar.',
                    $it['indice'] + 1, $it['produto']['codigo'], Dec::format($it['desconto_percentual'], 4, 0, 2), Dec::format($max, 4, 0, 2)
                );
            }
        }
        if ($calc['desconto_total_pct'] > $max) {
            $erros['desconto'] = sprintf(
                'Desconto de %s%% acima do seu limite (%s%%). Peça a um gerente para aplicar.',
                Dec::format($calc['desconto_total_pct'], 4, 0, 2), Dec::format($max, 4, 0, 2)
            );
        }
        return $erros;
    }

    private static function reservar(array $v): void
    {
        if (!Settings::bool('vendas_reserva_estoque')) {
            return;
        }
        foreach (DB::all('SELECT produto_id, SUM(quantidade) q FROM vendas_itens WHERE venda_id = ? GROUP BY produto_id', [(int) $v['id']]) as $it) {
            Estoque::reservar((int) $it['produto_id'], (int) $v['deposito_id'], Dec::milli((string) $it['q']));
        }
    }

    private static function liberarReservas(array $v): void
    {
        if ($v['status'] !== 'APROVADO' || !Settings::bool('vendas_reserva_estoque')) {
            return;
        }
        foreach (DB::all('SELECT produto_id, SUM(quantidade) q FROM vendas_itens WHERE venda_id = ? GROUP BY produto_id', [(int) $v['id']]) as $it) {
            Estoque::reservar((int) $it['produto_id'], (int) $v['deposito_id'], -Dec::milli((string) $it['q']));
        }
    }

    private static function centroCusto(array $v): ?int
    {
        if ($v['vendedor_id']) {
            $cc = DB::val('SELECT centro_custo_id FROM usuarios WHERE id = ?', [(int) $v['vendedor_id']]);
            if ($cc) {
                return (int) $cc;
            }
        }
        $cc = DB::val('SELECT centro_custo_padrao_id FROM empresas_unidades WHERE id = ?', [(int) $v['empresa_id']]);
        if ($cc) {
            return (int) $cc;
        }
        return CentrosCusto::padrao((int) $v['empresa_id']);
    }

    private static function avancarOportunidade(array $v, string $status, ?string $motivo = null): void
    {
        if (!$v['oportunidade_id']) {
            return;
        }
        $o = DB::one('SELECT id, status FROM oportunidades WHERE id = ?', [(int) $v['oportunidade_id']]);
        if (!$o || $o['status'] !== 'ABERTA') {
            return;
        }
        DB::update('oportunidades', [
            'status' => $status, 'venda_id' => (int) $v['id'], 'fechada_em' => DB::now(),
            'motivo_perda' => $status === 'PERDIDA' ? mb_substr((string) $motivo, 0, 255) : null,
        ], 'id = ?', [(int) $o['id']]);
        Audit::record('oportunidades', (int) $o['id'], $status === 'GANHA' ? 'GANHAR' : 'PERDER', ['status' => 'ABERTA'], ['status' => $status, 'venda_id' => (int) $v['id']], $motivo, (int) $v['empresa_id']);
    }

    private static function resumoAuditoria(array $v): array
    {
        return array_intersect_key($v, array_flip(['numero', 'status', 'cliente_id', 'vendedor_id', 'subtotal', 'desconto_itens', 'desconto', 'frete', 'total', 'validade',
            'previsao_entrega', 'prazo_dias_uteis', 'referencia_cliente', 'condicao_pagamento', 'tabela_preco_id']));
    }

    /** Na aprovação, a previsão automática (prazo em dias úteis contado da emissão) passa a contar da aprovação. */
    private static function previsaoNaAprovacao(array $v): ?string
    {
        $prazo = (int) ($v['prazo_dias_uteis'] ?? 0);
        if ($prazo > 0 && ($v['previsao_entrega'] === null || $v['previsao_entrega'] === self::adicionarDiasUteis((string) $v['data_emissao'], $prazo))) {
            return self::adicionarDiasUteis(date('Y-m-d'), $prazo);
        }
        return $v['previsao_entrega'];
    }

    private static function cents(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        return ($v === null || $v === '') ? 0 : (Dec::parse((string) $v, 2) ?? 0);
    }

    private static function data(string $v, string $campo): string
    {
        $v = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $v = substr($v, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw ValidationException::one($campo, 'Data inválida.');
        }
        return $v;
    }
}
