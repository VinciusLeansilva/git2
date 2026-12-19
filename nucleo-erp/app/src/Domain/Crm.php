<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Core\Validator;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * CRM da ferramentaria: oportunidades (com os dados da RFQ) em funil por etapa, atividades
 * (ligação, WhatsApp, reunião...) com próxima atividade sempre definida, ganho (abre a proposta
 * técnica em vendas) e perda com motivo categorizado para o relatório de perdas.
 *
 * Valores em centavos (int). Toda gravação é auditada; mudar de etapa gera a ação MOVER.
 */
final class Crm
{
    public const TIPOS_ATIVIDADE = [
        'LIGACAO' => 'Ligação', 'WHATSAPP' => 'WhatsApp', 'EMAIL' => 'E-mail', 'REUNIAO' => 'Reunião',
        'VISITA' => 'Visita técnica', 'TAREFA' => 'Tarefa', 'NOTA' => 'Anotação',
    ];
    public const ICONES_ATIVIDADE = [
        'LIGACAO' => 'phone', 'WHATSAPP' => 'whatsapp', 'EMAIL' => 'mail', 'REUNIAO' => 'users',
        'VISITA' => 'map-pin', 'TAREFA' => 'check-circle', 'NOTA' => 'doc',
    ];
    public const ORIGENS = [
        'Cliente da carteira', 'Indicação', 'Prospecção ativa', 'Feira/evento', 'Site', 'LinkedIn', 'Google',
        'WhatsApp', 'E-mail', 'Visita do vendedor', 'Outro',
    ];
    public const MOTIVOS_PERDA = [
        'Preço acima do esperado', 'Prazo de entrega', 'Perdemos para concorrente', 'Especificação técnica não atendida',
        'Projeto cancelado ou adiado pelo cliente', 'Cliente sem retorno', 'Capacidade da fábrica', 'Outro',
    ];
    public const STATUS = ['ABERTA' => ['Aberta', 'blue'], 'GANHA' => ['Ganha', 'green'], 'PERDIDA' => ['Perdida', 'red']];

    /** @return list<array<string,mixed>> etapas ativas em ordem */
    public static function etapas(): array
    {
        return DB::all('SELECT id, nome, ordem, probabilidade, cor FROM crm_etapas WHERE ativo = 1 ORDER BY ordem, id');
    }

    /**
     * Próxima atividade sugerida para quem chega à etapa (o usuário pode trocar).
     * @return array{tipo:string,titulo:string,vencimento:string}
     */
    public static function sugestao(array $etapa): array
    {
        $nome = mb_strtolower((string) ($etapa['nome'] ?? ''));
        [$tipo, $titulo, $dias] = match (true) {
            str_contains($nome, 'rfq') => ['TAREFA', 'Analisar desenho/3D e levantar horas de projeto e usinagem', 2],
            str_contains($nome, 'orçamento') || str_contains($nome, 'proposta') => ['LIGACAO', 'Confirmar recebimento da proposta técnica e tirar dúvidas', 3],
            str_contains($nome, 'negocia') => ['REUNIAO', 'Reunião de negociação: prazo, condições e marcos de pagamento', 2],
            default => ['LIGACAO', 'Primeiro contato: entender a peça, volume e prazo', 1],
        };
        return ['tipo' => $tipo, 'titulo' => $titulo, 'vencimento' => self::diasUteis($dias) . ' 09:00'];
    }

    /**
     * Valida o formulário da oportunidade. Junta todos os erros.
     * @param array<string,mixed> $in
     * @return array<string,mixed> colunas de oportunidades
     */
    public static function normalizar(array $in): array
    {
        $e = [];
        $txt = static fn (string $k, int $max): ?string => ($v = mb_substr(trim((string) ($in[$k] ?? '')), 0, $max)) !== '' ? $v : null;

        $titulo = $txt('titulo', 160);
        if ($titulo === null || mb_strlen($titulo) < 3) {
            $e['titulo'] = 'Descreva a oportunidade (ex.: "Molde 4 cavidades — tampa 28 mm").';
        }
        $parceiro = (int) ($in['parceiro_id'] ?? 0) ?: null;
        $contato = $txt('contato_nome', 120);
        if ($parceiro !== null) {
            $p = DB::one('SELECT id, nome, ativo, cliente FROM parceiros WHERE id = ?', [$parceiro]);
            if (!$p) {
                $e['parceiro_id'] = 'Cliente não encontrado. Escolha na lista.';
            } elseif (!(int) $p['ativo']) {
                $e['parceiro_id'] = sprintf('O cadastro "%s" está inativo.', $p['nome']);
            }
        } elseif ($contato === null) {
            $e['parceiro_id'] = 'Escolha o cliente cadastrado ou informe o nome do contato avulso.';
        }
        $tel = preg_replace('/\D/', '', (string) ($in['contato_telefone'] ?? '')) ?? '';
        if ($tel !== '' && !Validator::phone($tel)) {
            $e['contato_telefone'] = 'Telefone inválido (DDD + número).';
        }
        $email = $txt('contato_email', 190);
        if ($email !== null && !Validator::email($email)) {
            $e['contato_email'] = 'E-mail inválido.';
        }
        $valor = 0;
        if (trim((string) ($in['valor_estimado'] ?? '')) !== '') {
            $valor = Dec::parse((string) $in['valor_estimado'], 2);
            if ($valor === null || $valor < 0) {
                $e['valor_estimado'] = 'Valor inválido. Use o formato 12.500,00.';
                $valor = 0;
            } elseif ($valor > 99_999_999_999) {
                $e['valor_estimado'] = 'Valor acima do permitido.';
            }
        }
        $previsao = null;
        if (trim((string) ($in['previsao_fechamento'] ?? '')) !== '') {
            $previsao = self::data((string) $in['previsao_fechamento']);
            if ($previsao === null) {
                $e['previsao_fechamento'] = 'Data inválida.';
            }
        }
        $etapa = (int) ($in['etapa_id'] ?? 0);
        if (!DB::val('SELECT 1 FROM crm_etapas WHERE id = ? AND ativo = 1', [$etapa])) {
            $e['etapa_id'] = 'Escolha a etapa do funil.';
        }
        $resp = (int) ($in['responsavel_id'] ?? 0) ?: null;
        if ($resp !== null && !DB::val('SELECT 1 FROM usuarios WHERE id = ? AND ativo = 1', [$resp])) {
            $e['responsavel_id'] = 'Responsável inválido.';
        }
        $int = static function (string $k, int $max, string $msg) use ($in, &$e): ?int {
            $v = preg_replace('/[.\s]/', '', trim((string) ($in[$k] ?? ''))) ?? '';
            if ($v === '') {
                return null;
            }
            if (!ctype_digit($v) || (int) $v < 1 || (int) $v > $max) {
                $e[$k] = $msg;
                return null;
            }
            return (int) $v;
        };
        $cav = $int('rfq_cavidades', 256, 'Cavidades: número inteiro de 1 a 256.');
        $vol = $int('rfq_volume_anual', 999_999_999, 'Volume anual: número inteiro de peças.');
        $prazo = null;
        if (trim((string) ($in['rfq_prazo_desejado'] ?? '')) !== '') {
            $prazo = self::data((string) $in['rfq_prazo_desejado']);
            if ($prazo === null) {
                $e['rfq_prazo_desejado'] = 'Data inválida.';
            }
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        return [
            'titulo' => $titulo, 'parceiro_id' => $parceiro,
            'contato_nome' => $contato, 'contato_telefone' => $tel !== '' ? $tel : null,
            'contato_email' => $email !== null ? mb_strtolower($email) : null,
            'responsavel_id' => $resp, 'etapa_id' => $etapa, 'valor_estimado' => Dec::money($valor),
            'previsao_fechamento' => $previsao, 'origem' => $txt('origem', 40),
            'rfq_referencia' => $txt('rfq_referencia', 60), 'rfq_peca' => $txt('rfq_peca', 160), 'rfq_material' => $txt('rfq_material', 80),
            'rfq_cavidades' => $cav, 'rfq_volume_anual' => $vol, 'rfq_prazo_desejado' => $prazo,
            'observacoes' => $txt('observacoes', 5000),
        ];
    }

    /**
     * Cria ou altera uma oportunidade. Na criação, a próxima atividade (proxima_tipo, proxima_titulo,
     * proxima_vencimento) é registrada junto; se vier vazia, usa a sugestão da etapa.
     * @param array<string,mixed> $in
     */
    public static function salvar(?int $id, array $in, ?int $versao = null): int
    {
        $dados = self::normalizar($in);
        return DB::tx(static function () use ($id, $in, $versao, $dados): int {
            if ($id === null) {
                $proxima = self::normalizarAtividade([
                    'tipo' => $in['proxima_tipo'] ?? '', 'titulo' => $in['proxima_titulo'] ?? '', 'vencimento' => $in['proxima_vencimento'] ?? '',
                ], 'proxima_', true);
                $dados['responsavel_id'] ??= Auth::id();
                $dados['empresa_id'] = Empresa::id();
                $dados['status'] = 'ABERTA';
                $dados['etapa_desde'] = DB::now();
                $dados['ordem'] = self::topo((int) $dados['etapa_id']);
                $id = Repo::insert('oportunidades', $dados);
                self::gravarAtividade($id, $proxima + ['responsavel_id' => $dados['responsavel_id']]);
                return $id;
            }
            $atual = self::travar($id);
            if ($atual['status'] !== 'ABERTA') {
                // Fechada: só observações e dados de contato/RFQ continuam editáveis; etapa e valor ficam como estavam.
                $dados['etapa_id'] = (int) $atual['etapa_id'];
            }
            if ((int) $dados['etapa_id'] !== (int) $atual['etapa_id']) {
                $dados['etapa_desde'] = DB::now();
                $dados['ordem'] = self::topo((int) $dados['etapa_id']);
            }
            Repo::update('oportunidades', $id, $dados, $versao);
            return $id;
        });
    }

    /**
     * Move a oportunidade no funil (arrastar e soltar, teclado ou menu "Mover para…").
     * Ao trocar de etapa sem nenhuma atividade pendente, exige a próxima atividade ($proxima: tipo, titulo, vencimento).
     * @param array<string,mixed>|null $proxima
     * @return array{id:int,etapa_id:int,versao:int,ordem:int}
     */
    public static function mover(int $id, int $etapaId, int $posicao, ?int $versao = null, ?array $proxima = null): array
    {
        if (!Auth::can('crm.editar') && !Auth::sistema()) {
            throw new HttpException(403, 'Seu perfil não pode mover oportunidades.');
        }
        return DB::tx(static function () use ($id, $etapaId, $posicao, $versao, $proxima): array {
            $o = self::travar($id);
            if ($o['status'] !== 'ABERTA') {
                throw new HttpException(409, 'Esta oportunidade já foi ' . ($o['status'] === 'GANHA' ? 'ganha' : 'perdida') . ' e não está mais no funil.');
            }
            if ($versao !== null && (int) $o['versao'] !== $versao) {
                throw new HttpException(409, 'Esta oportunidade foi alterada por outra pessoa. Recarregue o funil para ver a posição atual.');
            }
            $etapa = DB::one('SELECT * FROM crm_etapas WHERE id = ? AND ativo = 1', [$etapaId]);
            if (!$etapa) {
                throw ValidationException::one('etapa_id', 'Etapa inválida.');
            }
            $trocou = (int) $o['etapa_id'] !== $etapaId;
            $pendentes = (int) DB::val('SELECT COUNT(*) FROM atividades WHERE oportunidade_id = ? AND concluida_em IS NULL AND tipo <> \'NOTA\'', [$id]);
            $novaAtividade = null;
            if ($proxima !== null && array_filter($proxima, static fn ($v) => trim((string) $v) !== '')) {
                $novaAtividade = self::normalizarAtividade($proxima, 'proxima_', true);
            } elseif ($trocou && $pendentes === 0) {
                throw new ValidationException(['proxima' => 'Defina a próxima atividade para não esquecer este negócio.'],
                    'Defina a próxima atividade antes de mover para "' . $etapa['nome'] . '".');
            }
            // Reordena a coluna de destino com a oportunidade na posição pedida (0 = topo).
            $ids = array_map('intval', DB::col(
                "SELECT id FROM oportunidades WHERE empresa_id = ? AND status = 'ABERTA' AND etapa_id = ? AND id <> ? ORDER BY ordem, id FOR UPDATE",
                [(int) $o['empresa_id'], $etapaId, $id]
            ));
            $posicao = max(0, min($posicao, count($ids)));
            array_splice($ids, $posicao, 0, [$id]);
            foreach ($ids as $i => $oid) {
                if ($oid !== $id) {
                    DB::exec('UPDATE oportunidades SET ordem = ? WHERE id = ? AND ordem <> ?', [$i, $oid, $i]);
                }
            }
            $dados = ['etapa_id' => $etapaId, 'ordem' => $posicao];
            if ($trocou) {
                $dados['etapa_desde'] = DB::now();
            }
            $antes = ['etapa_id' => (int) $o['etapa_id'], 'ordem' => (int) $o['ordem']];
            if ($antes === $dados || (!$trocou && (int) $o['ordem'] === $posicao)) {
                return ['id' => $id, 'etapa_id' => $etapaId, 'versao' => (int) $o['versao'], 'ordem' => $posicao];
            }
            $novo = Repo::update('oportunidades', $id, $dados, null, $trocou ? 'MOVER' : 'REORDENAR');
            if ($trocou) {
                // Rótulo legível da etapa no histórico.
                Audit::record('oportunidades', $id, 'ETAPA', ['etapa' => DB::val('SELECT nome FROM crm_etapas WHERE id = ?', [(int) $o['etapa_id']])], ['etapa' => $etapa['nome']], null, (int) $o['empresa_id']);
            }
            if ($novaAtividade !== null) {
                self::gravarAtividade($id, $novaAtividade + ['responsavel_id' => $o['responsavel_id'] ? (int) $o['responsavel_id'] : Auth::id()]);
            }
            return ['id' => $id, 'etapa_id' => $etapaId, 'versao' => (int) $novo['versao'], 'ordem' => $posicao];
        });
    }

    /**
     * Registra uma atividade. Com "concluida" = 1 (ex.: ligação feita agora), já nasce concluída.
     * @param array<string,mixed> $in tipo, titulo, descricao, vencimento, concluida, oportunidade_id|parceiro_id, responsavel_id
     */
    public static function registrarAtividade(array $in): int
    {
        $concluida = !empty($in['concluida']);
        $a = self::normalizarAtividade($in, '', !$concluida);
        $op = (int) ($in['oportunidade_id'] ?? 0) ?: null;
        $parceiro = (int) ($in['parceiro_id'] ?? 0) ?: null;
        if ($op === null && $parceiro === null && empty($in['avulsa'])) {
            throw ValidationException::one('oportunidade_id', 'Vincule a atividade a uma oportunidade ou cliente.');
        }
        return DB::tx(static function () use ($a, $op, $parceiro, $concluida, $in): int {
            if ($op !== null) {
                $o = self::travar($op);
                $parceiro = $o['parceiro_id'] ? (int) $o['parceiro_id'] : $parceiro;
            }
            $resp = (int) ($in['responsavel_id'] ?? 0) ?: null;
            if ($resp !== null && !DB::val('SELECT 1 FROM usuarios WHERE id = ? AND ativo = 1', [$resp])) {
                throw ValidationException::one('responsavel_id', 'Responsável inválido.');
            }
            return self::gravarAtividade($op, $a + [
                'parceiro_id' => $parceiro, 'responsavel_id' => $resp ?? Auth::id(),
                'concluida_em' => $concluida || $a['tipo'] === 'NOTA' ? DB::now() : null,
            ]);
        });
    }

    /** Conclui uma atividade pendente (com o resultado opcional anexado à descrição). */
    public static function concluirAtividade(int $id, ?string $resultado = null): void
    {
        DB::tx(static function () use ($id, $resultado): void {
            $a = DB::one('SELECT * FROM atividades WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::id()])
                ?? throw new HttpException(404, 'Atividade não encontrada.');
            if ($a['concluida_em'] !== null) {
                throw new HttpException(409, 'Esta atividade já foi concluída.');
            }
            $resultado = trim((string) $resultado);
            $desc = $a['descricao'];
            if ($resultado !== '') {
                $desc = trim(($desc ? $desc . "\n" : '') . 'Resultado: ' . mb_substr($resultado, 0, 1000));
            }
            DB::update('atividades', ['concluida_em' => DB::now(), 'descricao' => $desc], 'id = ?', [$id]);
            Audit::record('atividades', $id, 'CONCLUIR', ['concluida_em' => null], ['concluida_em' => DB::now(), 'resultado' => $resultado ?: null], null, (int) $a['empresa_id']);
        });
    }

    /**
     * Marca como ganha vinculando uma proposta/pedido já criado para a oportunidade.
     * Sem proposta, o ganho começa em vendas: /vendas/nova?oportunidade_id= (a aprovação da proposta marca a oportunidade como ganha).
     */
    public static function ganhar(int $id, int $vendaId): void
    {
        DB::tx(static function () use ($id, $vendaId): void {
            $o = self::travar($id);
            if ($o['status'] !== 'ABERTA') {
                throw new HttpException(409, 'Esta oportunidade já está ' . ($o['status'] === 'GANHA' ? 'ganha' : 'perdida') . '.');
            }
            $v = DB::one('SELECT id, numero, status, cliente_id, oportunidade_id, empresa_id FROM vendas WHERE id = ?', [$vendaId]);
            if (!$v || (int) $v['empresa_id'] !== (int) $o['empresa_id']) {
                throw ValidationException::one('venda_id', 'Proposta não encontrada nesta empresa.');
            }
            if (in_array($v['status'], ['CANCELADO', 'PERDIDO'], true)) {
                throw ValidationException::one('venda_id', 'A proposta nº ' . $v['numero'] . ' está cancelada ou perdida.');
            }
            $daOportunidade = (int) $v['oportunidade_id'] === $id;
            $mesmoCliente = $o['parceiro_id'] !== null && (int) $v['cliente_id'] === (int) $o['parceiro_id'];
            if (!$daOportunidade && !$mesmoCliente) {
                throw ValidationException::one('venda_id', 'A proposta nº ' . $v['numero'] . ' é de outro cliente.');
            }
            if ($v['oportunidade_id'] !== null && !$daOportunidade) {
                throw ValidationException::one('venda_id', 'A proposta nº ' . $v['numero'] . ' já está vinculada a outra oportunidade.');
            }
            if (!$daOportunidade) {
                DB::update('vendas', ['oportunidade_id' => $id], 'id = ?', [$vendaId]);
                Audit::record('vendas', $vendaId, 'VINCULAR_CRM', ['oportunidade_id' => null], ['oportunidade_id' => $id], null, (int) $v['empresa_id']);
            }
            Repo::update('oportunidades', $id, ['status' => 'GANHA', 'venda_id' => $vendaId, 'fechada_em' => DB::now(), 'motivo_perda' => null, 'motivo_perda_tipo' => null], null, 'GANHAR');
        });
    }

    /** Perde a oportunidade: categoria da lista + justificativa (mín. 10 caracteres). */
    public static function perder(int $id, string $tipo, string $detalhe): void
    {
        $e = [];
        if (!in_array($tipo, self::MOTIVOS_PERDA, true)) {
            $e['motivo_tipo'] = 'Escolha o motivo da perda.';
        }
        try {
            $detalhe = Repo::motivo($detalhe, 'motivo');
        } catch (ValidationException) {
            $e['motivo'] = 'Conte o que aconteceu (mínimo 10 caracteres): concorrente, preço praticado, prazo pedido…';
        }
        if ($e) {
            throw new ValidationException($e, 'Informe o motivo da perda.');
        }
        DB::tx(static function () use ($id, $tipo, $detalhe): void {
            $o = self::travar($id);
            if ($o['status'] !== 'ABERTA') {
                throw new HttpException(409, 'Somente oportunidades abertas podem ser perdidas.');
            }
            Repo::update('oportunidades', $id, [
                'status' => 'PERDIDA', 'motivo_perda_tipo' => $tipo, 'motivo_perda' => mb_substr($detalhe, 0, 255), 'fechada_em' => DB::now(),
            ], null, 'PERDER', $tipo . ': ' . $detalhe);
        });
    }

    /** Reabre uma oportunidade perdida (ou ganha sem proposta vinculada), de volta ao funil. */
    public static function reabrir(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $o = self::travar($id);
            if ($o['status'] === 'ABERTA') {
                throw new HttpException(409, 'A oportunidade já está aberta.');
            }
            if ($o['status'] === 'GANHA' && $o['venda_id'] !== null) {
                $st = DB::val('SELECT status FROM vendas WHERE id = ?', [(int) $o['venda_id']]);
                if (!in_array($st, ['CANCELADO', 'PERDIDO'], true)) {
                    throw new HttpException(409, 'Esta oportunidade tem proposta/pedido ativo em vendas. Cancele ou perca a proposta antes de reabrir.');
                }
            }
            Repo::update('oportunidades', $id, [
                'status' => 'ABERTA', 'fechada_em' => null, 'motivo_perda' => null, 'motivo_perda_tipo' => null, 'venda_id' => null,
                'etapa_desde' => DB::now(), 'ordem' => self::topo((int) $o['etapa_id']),
            ], null, 'REABRIR', $motivo);
        });
    }

    /** Valor ponderado pela probabilidade da etapa (centavos). */
    public static function ponderado(int $valorCents, int $probabilidade): int
    {
        return Dec::mulDiv($valorCents, max(0, min(100, $probabilidade)), 100);
    }

    /** Oportunidade da empresa ativa, travada para gravação. @return array<string,mixed> */
    public static function travar(int $id): array
    {
        $o = DB::one('SELECT * FROM oportunidades WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::id()]);
        if (!$o) {
            throw new HttpException(404, 'Oportunidade não encontrada nesta empresa.');
        }
        return $o;
    }

    /**
     * @param array<string,mixed> $in
     * @return array{tipo:string,titulo:string,descricao:?string,vencimento:?string}
     */
    private static function normalizarAtividade(array $in, string $prefixo, bool $exigeVencimento): array
    {
        $e = [];
        $tipo = strtoupper(trim((string) ($in['tipo'] ?? '')));
        if (!isset(self::TIPOS_ATIVIDADE[$tipo])) {
            $e[$prefixo . 'tipo'] = 'Escolha o tipo da atividade.';
            $tipo = 'TAREFA';
        }
        $titulo = mb_substr(trim((string) ($in['titulo'] ?? '')), 0, 160);
        if ($titulo === '') {
            $titulo = self::TIPOS_ATIVIDADE[$tipo];
            if ($exigeVencimento && $prefixo !== '') {
                $e[$prefixo . 'titulo'] = 'Descreva a próxima atividade.';
            }
        }
        $venc = null;
        $vIn = trim((string) ($in['vencimento'] ?? ''));
        if ($vIn !== '') {
            $venc = self::dataHora($vIn);
            if ($venc === null) {
                $e[$prefixo . 'vencimento'] = 'Data e hora inválidas.';
            }
        } elseif ($exigeVencimento && $tipo !== 'NOTA') {
            $e[$prefixo . 'vencimento'] = 'Informe quando fazer.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique a atividade.');
        }
        $desc = mb_substr(trim((string) ($in['descricao'] ?? '')), 0, 5000);
        return ['tipo' => $tipo, 'titulo' => $titulo, 'descricao' => $desc !== '' ? $desc : null, 'vencimento' => $venc];
    }

    /** @param array<string,mixed> $a */
    private static function gravarAtividade(?int $oportunidadeId, array $a): int
    {
        $row = [
            'empresa_id' => Empresa::id(), 'oportunidade_id' => $oportunidadeId,
            'parceiro_id' => $a['parceiro_id'] ?? ($oportunidadeId ? (DB::val('SELECT parceiro_id FROM oportunidades WHERE id = ?', [$oportunidadeId]) ?: null) : null),
            'tipo' => $a['tipo'], 'titulo' => $a['titulo'], 'descricao' => $a['descricao'] ?? null, 'vencimento' => $a['vencimento'] ?? null,
            'concluida_em' => $a['concluida_em'] ?? null, 'responsavel_id' => $a['responsavel_id'] ?? Auth::id(), 'criado_por' => Auth::id(),
        ];
        $id = DB::insert('atividades', $row);
        Audit::record('atividades', $id, 'CRIAR', null, $row, null, (int) $row['empresa_id']);
        return $id;
    }

    /** Ordem para entrar no topo da coluna. */
    private static function topo(int $etapaId): int
    {
        return (int) DB::val("SELECT COALESCE(MIN(ordem), 1) - 1 FROM oportunidades WHERE empresa_id = ? AND status = 'ABERTA' AND etapa_id = ?", [Empresa::id(), $etapaId]);
    }

    private static function diasUteis(int $n): string
    {
        $t = time();
        while ($n > 0) {
            $t = strtotime('+1 day', $t);
            if ((int) date('N', $t) < 6) {
                $n--;
            }
        }
        return date('Y-m-d', $t);
    }

    private static function data(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $dt && $dt->format('Y-m-d') === $v && $v >= '2000-01-01' && $v <= '2100-12-31' ? $v : null;
    }

    private static function dataHora(string $v): ?string
    {
        $v = trim(str_replace('T', ' ', $v));
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})(?:\s+(\d{2}:\d{2}))?$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1] " . ($m[4] ?? '09:00');
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            $v .= ' 09:00';
        }
        $v = substr($v, 0, 16);
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $v);
        if (!$dt || $dt->format('Y-m-d H:i') !== $v || $v < '2000-01-01' || $v > '2100-12-31') {
            return null;
        }
        return $v . ':00';
    }
}
