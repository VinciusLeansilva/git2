<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\Mailer;
use Erp\Core\Settings;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Core\Validator;
use Erp\Domain\Fiscal\Configuracao;
use Erp\Domain\Fiscal\Municipios;
use Erp\Domain\Fiscal\Tabelas;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Empresas, filiais e unidades de negócio. A matriz (EMPRESA) é criada na instalação com o plano de contas;
 * aqui se completam os dados cadastrais e fiscais (emitente da NF-e) e se criam filiais e unidades para rateio.
 */
final class Empresas
{
    public const TIPOS = ['EMPRESA' => 'Matriz', 'FILIAL' => 'Filial', 'UNIDADE_NEGOCIO' => 'Unidade de negócio'];

    /** @param array<string,mixed> $in */
    public static function salvar(?int $id, array $in, ?int $versao = null): int
    {
        self::exigirPermissao();
        $atual = $id !== null ? self::find($id) : null;
        $tipo = $atual ? (string) $atual['tipo'] : (string) ($in['tipo'] ?? '');
        $e = [];
        if (!$atual && !in_array($tipo, ['FILIAL', 'UNIDADE_NEGOCIO'], true)) {
            $e['tipo'] = 'Escolha se é filial (outro CNPJ) ou unidade de negócio (só para rateio gerencial).';
        }
        $s = static fn (string $k, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($in[$k] ?? ''))), 0, $max);
        $dig = static fn (string $k): string => preg_replace('/\D/', '', (string) ($in[$k] ?? '')) ?? '';
        $nome = $s('nome', 120);
        if (mb_strlen($nome) < 2) {
            $e['nome'] = 'Informe o nome usado no sistema (ex.: TechMold\'s — Joinville).';
        }
        $parent = $atual ? ($atual['parent_id'] !== null ? (int) $atual['parent_id'] : null) : (int) ($in['parent_id'] ?? 0);
        if (!$atual && $tipo !== 'EMPRESA') {
            if (!$parent || !DB::val("SELECT 1 FROM empresas_unidades WHERE id = ? AND tipo = 'EMPRESA' AND ativo = 1", [$parent])) {
                $e['parent_id'] = 'Escolha a matriz.';
            }
        }
        $dados = ['nome' => $nome];
        if ($tipo !== 'UNIDADE_NEGOCIO') {
            $cnpj = $dig('cnpj');
            if ($cnpj !== '' && !Validator::cnpj($cnpj)) {
                $e['cnpj'] = 'CNPJ inválido.';
            } elseif ($cnpj !== '' && DB::val('SELECT 1 FROM empresas_unidades WHERE cnpj = ? AND id <> ?', [$cnpj, $id ?? 0])) {
                $e['cnpj'] = 'Este CNPJ já está em outra empresa ou filial.';
            }
            $ieIn = strtoupper(trim((string) ($in['ie'] ?? '')));
            $ie = $ieIn === 'ISENTO' ? 'ISENTO' : (preg_replace('/\D/', '', $ieIn) ?? '');
            if ($ieIn !== '' && ($ie === '' || preg_match('/[A-Z]/', $ieIn) && $ie !== 'ISENTO' || !Configuracao::ieValida($ie))) {
                $e['ie'] = 'Inscrição estadual: só números (2 a 14 dígitos) ou ISENTO.';
            }
            $crt = (int) ($in['crt'] ?? 0);
            if ($crt !== 0 && !isset(Tabelas::CRT[$crt])) {
                $e['crt'] = 'Regime tributário inválido.';
            }
            $cnae = $dig('cnae');
            if ($cnae !== '' && strlen($cnae) !== 7) {
                $e['cnae'] = 'O CNAE tem 7 dígitos.';
            }
            $cep = $dig('cep');
            if ($cep !== '' && !Validator::cep($cep)) {
                $e['cep'] = 'CEP inválido.';
            }
            $uf = strtoupper($s('uf', 2));
            if ($uf !== '' && !Validator::uf($uf)) {
                $e['uf'] = 'UF inválida.';
            }
            $cidade = $s('cidade', 80);
            $ibge = $dig('codigo_municipio');
            if ($uf !== '' && !isset($e['uf']) && $cidade !== '') {
                if ($ibge === '' || !Municipios::valido($ibge, $uf)) {
                    $ibge = (string) Municipios::codigo($cidade, $uf);
                }
                if ($ibge === '' || !Municipios::valido($ibge, $uf)) {
                    $e['cidade'] = 'Cidade não encontrada no IBGE para a UF ' . $uf . '. Confira a grafia (o CEP preenche sozinho).';
                }
            } else {
                $ibge = '';
            }
            $fone = $dig('telefone');
            if ($fone !== '' && !Validator::phone($fone)) {
                $e['telefone'] = 'Telefone com DDD.';
            }
            $email = mb_strtolower($s('email', 190));
            if ($email !== '' && !Validator::email($email)) {
                $e['email'] = 'E-mail inválido.';
            }
            $dados += [
                'razao_social' => $s('razao_social', 160) ?: null, 'cnpj' => $cnpj ?: null, 'ie' => $ie ?: null, 'im' => $s('im', 20) ?: null,
                'crt' => $crt ?: null, 'cnae' => $cnae ?: null, 'cep' => $cep ?: null, 'logradouro' => $s('logradouro', 160) ?: null,
                'numero' => $s('numero', 20) ?: null, 'complemento' => $s('complemento', 80) ?: null, 'bairro' => $s('bairro', 80) ?: null,
                'cidade' => $ibge !== '' ? (Municipios::nome($ibge) ?? $cidade) : ($cidade ?: null), 'uf' => $uf ?: null,
                'codigo_municipio' => $ibge ?: null, 'telefone' => $fone ?: null, 'email' => $email ?: null,
            ];
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        if ($atual) {
            Repo::update('empresas_unidades', (int) $id, $dados, $versao);
            Empresa::reset();
            return (int) $id;
        }
        return Repo::insert('empresas_unidades', $dados + ['tipo' => $tipo, 'parent_id' => $parent]);
    }

    public static function inativar(int $id, string $motivo): void
    {
        self::exigirPermissao();
        $emp = self::find($id);
        if (!(int) $emp['ativo']) {
            throw new HttpException(409, 'Já está inativa.');
        }
        if ($emp['tipo'] === 'EMPRESA') {
            throw new HttpException(409, 'A matriz não pode ser inativada: ela guarda o plano de contas, os fechamentos e o histórico fiscal.');
        }
        if ($id === Empresa::idOrNull()) {
            throw new HttpException(409, 'Você está operando nesta filial. Troque de empresa no topo da tela antes de inativá-la.');
        }
        Repo::inativar('empresas_unidades', $id, $motivo);
    }

    public static function reativar(int $id, string $motivo): void
    {
        self::exigirPermissao();
        $emp = self::find($id);
        if ((int) $emp['ativo']) {
            throw new HttpException(409, 'Já está ativa.');
        }
        Repo::reativar('empresas_unidades', $id, $motivo);
    }

    /** @return array<string,mixed> */
    public static function find(int $id): array
    {
        $emp = DB::one('SELECT * FROM empresas_unidades WHERE id = ?', [$id]);
        if (!$emp) {
            throw new HttpException(404, 'Empresa não encontrada.');
        }
        return $emp;
    }

    /**
     * O que falta para a empresa/filial emitir NF-e (vazio = pronta).
     * @param array<string,mixed> $emp
     * @return list<array{campo:string,texto:string}>
     */
    public static function pendenciasNfe(array $emp): array
    {
        return $emp['tipo'] === 'UNIDADE_NEGOCIO' ? [] : Configuracao::pendenciasEmitente($emp);
    }

    private static function exigirPermissao(): void
    {
        if (!Auth::sistema() && !Auth::can('admin.empresas')) {
            throw new HttpException(403, 'Seu perfil não pode alterar empresas e filiais.');
        }
    }
    // ------------------------------------------------------------------ configurações gerais

    /** @var array<string,array<string,array{0:string,1:string}>> seção => chave => [tipo, rótulo] */
    public const CONFIG = [
        'gerais' => [
            'app_nome' => ['texto', 'Nome do sistema'], 'cor_primaria' => ['cor', 'Cor principal'], 'empresa_email' => ['email', 'E-mail de contato da empresa'],
        ],
        'vendas' => [
            'vendas_validade_orcamento_dias' => ['dias', 'Validade padrão da proposta'], 'vendas_desconto_max_percentual' => ['pct', 'Desconto máximo padrão'],
            'vendas_aliquota_impostos' => ['pct', 'Impostos sobre a venda (estimativa gerencial)'], 'vendas_reserva_estoque' => ['bool', 'Reservar estoque ao aprovar o pedido'],
            'estoque_permite_negativo' => ['bool', 'Permitir estoque negativo'], 'lembrete_vencimentos' => ['bool', 'Avisar títulos vencendo'],
        ],
        'orcamento' => [
            'orcamento_politica' => ['politica', 'Quando a despesa passa do orçamento'], 'orcamento_tolerancia_percentual' => ['pct', 'Tolerância antes de alertar/bloquear'],
        ],
        'seguranca' => [
            'seg_2fa_obrigatorio_admin' => ['bool', 'Verificação em 2 etapas obrigatória para administradores'],
            'seg_inatividade_minutos' => ['minutos', 'Encerrar a sessão após inatividade'], 'seg_sessao_max_horas' => ['horas', 'Duração máxima da sessão'],
        ],
        'email' => [
            'mail_transport' => ['transporte', 'Forma de envio'], 'mail_from' => ['email', 'E-mail do remetente'], 'mail_from_name' => ['texto', 'Nome do remetente'],
            'smtp_host' => ['texto', 'Servidor SMTP'], 'smtp_port' => ['porta', 'Porta'], 'smtp_encryption' => ['cifra', 'Criptografia'],
            'smtp_user' => ['texto', 'Usuário SMTP'], 'smtp_pass' => ['senha', 'Senha SMTP'],
        ],
    ];

    /**
     * Valida e grava uma seção de configurações; a mudança fica na auditoria (segredos mascarados).
     * @param array<string,mixed> $in
     */
    public static function salvarConfiguracoes(string $secao, array $in): void
    {
        if (!Auth::sistema() && !Auth::can('admin.configuracoes')) {
            throw new HttpException(403, 'Seu perfil não pode alterar as configurações.');
        }
        $campos = self::CONFIG[$secao] ?? throw new HttpException(404, 'Seção de configurações inexistente.');
        $e = [];
        $novos = [];
        foreach ($campos as $k => [$tipo, $rot]) {
            $v = trim((string) ($in[$k] ?? ''));
            $int = static fn (int $min, int $max) => ctype_digit($v) && (int) $v >= $min && (int) $v <= $max;
            switch ($tipo) {
                case 'bool':
                    $v = !empty($in[$k]) ? '1' : '0';
                    break;
                case 'texto':
                    $v = mb_substr($v, 0, 120);
                    if ($k === 'app_nome' && mb_strlen($v) < 2) {
                        $e[$k] = 'Informe o nome exibido no topo e nos e-mails.';
                    }
                    break;
                case 'email':
                    $v = mb_strtolower($v);
                    if ($v !== '' && !Validator::email($v)) {
                        $e[$k] = 'E-mail inválido.';
                    }
                    break;
                case 'cor':
                    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
                        $e[$k] = 'Cor no formato #RRGGBB.';
                    }
                    $v = strtolower($v);
                    break;
                case 'dias':
                    $int(1, 365) || $e[$k] = 'Entre 1 e 365 dias.';
                    break;
                case 'minutos':
                    $int(5, 1440) || $e[$k] = 'Entre 5 e 1440 minutos.';
                    break;
                case 'horas':
                    $int(1, 72) || $e[$k] = 'Entre 1 e 72 horas.';
                    break;
                case 'porta':
                    $v === '' || $int(1, 65535) || $e[$k] = 'Porta inválida.';
                    break;
                case 'pct':
                    $p = Dec::parse($v === '' ? '0' : $v, Dec::PCT);
                    if ($p === null || $p < 0 || $p > 1_000_000) {
                        $e[$k] = 'Percentual entre 0 e 100.';
                    } else {
                        $v = rtrim(rtrim(Dec::fromE4($p), '0'), '.');
                    }
                    break;
                case 'politica':
                    in_array($v, ['ALERTA', 'BLOQUEIO'], true) || $e[$k] = 'Escolha alerta ou bloqueio.';
                    break;
                case 'transporte':
                    in_array($v, ['mail', 'smtp', 'log'], true) || $e[$k] = 'Forma de envio inválida.';
                    break;
                case 'cifra':
                    in_array($v, ['ssl', 'tls', ''], true) || $e[$k] = 'Criptografia inválida.';
                    break;
                case 'senha':
                    if ($v === '') {
                        continue 2; // em branco = mantém a senha gravada
                    }
                    break;
            }
            $novos[$k] = $v;
        }
        if ($secao === 'email' && ($novos['mail_transport'] ?? '') === 'smtp' && ($novos['smtp_host'] ?? '') === '') {
            $e['smtp_host'] = 'Informe o servidor SMTP.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        $antes = [];
        $depois = [];
        foreach ($novos as $k => $v) {
            $atual = Settings::get($k);
            if ($atual !== $v) {
                $antes[$k] = $atual;
                $depois[$k] = $v;
            }
        }
        if (!$depois) {
            return;
        }
        DB::tx(static function () use ($secao, $antes, $depois): void {
            Settings::setMany($depois);
            Audit::record('configuracoes', $secao, 'EDITAR', $antes, $depois);
        });
        Settings::flush();
    }

    /** E-mail de teste pela fila; grava a data do teste. */
    public static function testarEmail(string $para): int
    {
        if (!Auth::sistema() && !Auth::can('admin.configuracoes')) {
            throw new HttpException(403, 'Seu perfil não pode alterar as configurações.');
        }
        $para = mb_strtolower(trim($para));
        if (!Validator::email($para)) {
            throw ValidationException::one('email_teste', 'Informe um e-mail válido para o teste.');
        }
        $id = Mailer::queue($para, null, 'Teste de envio — ' . Settings::appName(),
            '<p>Este é um e-mail de teste enviado por ' . e(Auth::nome()) . ' em ' . e(date('d/m/Y H:i')) . '.</p><p>Se chegou, o envio de e-mails está funcionando.</p>', 'teste');
        Settings::set('mail_tested_at', date('Y-m-d H:i:s'));
        Audit::record('configuracoes', 'email', 'TESTAR_EMAIL', null, ['para' => $para]);
        return $id;
    }

    /**
     * Remove os dados de demonstração (Seeds::removerDemonstracao) com a confirmação digitada.
     * @return array<string,int>
     */
    public static function removerDemonstracao(string $motivo, string $confirmacao): array
    {
        if (!Auth::sistema() && !Auth::can('admin.configuracoes')) {
            throw new HttpException(403, 'Seu perfil não pode alterar as configurações.');
        }
        $e = [];
        if (mb_strlen(trim($motivo)) < 10) {
            $e['motivo'] = 'Informe a justificativa (mínimo de 10 caracteres).';
        }
        if (trim($confirmacao) !== 'REMOVER') {
            $e['confirmacao'] = 'Digite REMOVER (em maiúsculas) para confirmar.';
        }
        if ($e) {
            throw new ValidationException($e, 'Confirme a remoção.');
        }
        return Seeds::removerDemonstracao(trim($motivo));
    }

    /** @return array<string,int> registros de demonstração por tipo (para mostrar antes de remover) */
    public static function contagemDemonstracao(): array
    {
        $out = [];
        foreach (['vendas' => 'Vendas e propostas', 'compras' => 'Compras', 'produtos' => 'Produtos e serviços', 'parceiros' => 'Clientes e fornecedores',
            'lancamentos' => 'Títulos financeiros', 'bens' => 'Máquinas e bens', 'colaboradores' => 'Colaboradores', 'oportunidades' => 'Oportunidades'] as $t => $rot) {
            try {
                $n = (int) DB::val("SELECT COUNT(*) FROM `$t` WHERE demo = 1");
            } catch (\PDOException) {
                $n = 0;
            }
            if ($n > 0) {
                $out[$rot] = $n;
            }
        }
        return $out;
    }
}
