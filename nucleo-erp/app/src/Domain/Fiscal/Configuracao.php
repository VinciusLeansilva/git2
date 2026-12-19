<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\App;
use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\Str;
use Erp\Core\ValidationException;
use Erp\Core\Validator;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Numeracao;
use Erp\Platform\Repo;

/**
 * Configuração fiscal (prefixo fiscal_ nas configurações): ambiente, série e numeração, transporte,
 * natureza da operação, textos, CSC, responsável técnico e XML autorizado ao contador.
 * O emitente é a empresa/filial ativa (empresas_unidades); a numeração é por empresa, série e ambiente.
 */
final class Configuracao
{
    public const TRANSPORTES = ['simulado' => 'SEFAZ simulada (sem comunicação, para testes)', 'real' => 'SEFAZ real (web services com o certificado)'];


    public static function ambiente(): int
    {
        return Settings::get('fiscal_ambiente', '2') === '1' ? 1 : 2;
    }

    public static function serie(): int
    {
        $s = Settings::int('fiscal_serie', 1);
        return $s >= 0 && $s <= 889 ? $s : 1;
    }

    public static function transporte(): string
    {
        $t = Settings::get('fiscal_transporte', '');
        if (!isset(self::TRANSPORTES[$t])) {
            $t = App::env() === 'production' ? 'real' : 'simulado';
        }
        return $t;
    }

    /** Sequência sem lacunas da série no ambiente (homologação e produção não se misturam). */
    public static function sequencia(?int $serie = null, ?int $ambiente = null): string
    {
        return (($ambiente ?? self::ambiente()) === 1 ? 'NFE_' : 'NFE_H') . ($serie ?? self::serie());
    }

    public static function proximoNumero(?int $empresaId = null): int
    {
        return Numeracao::espiar(self::sequencia(), $empresaId);
    }

    /** Maior número já usado (qualquer situação) na série/ambiente da empresa. */
    public static function ultimoNumero(int $empresaId, int $serie, int $ambiente): int
    {
        return (int) DB::val('SELECT COALESCE(MAX(numero), 0) FROM nfes WHERE empresa_id = ? AND modelo = 55 AND serie = ? AND ambiente = ?', [$empresaId, $serie, $ambiente]);
    }

    /** @return array<string,mixed> */
    public static function dados(): array
    {
        $empresaId = Empresa::id();
        return [
            'ambiente' => self::ambiente(),
            'serie' => self::serie(),
            'proximo_numero' => self::proximoNumero($empresaId),
            'ultimo_numero' => self::ultimoNumero($empresaId, self::serie(), self::ambiente()),
            'natureza_operacao' => Settings::get('fiscal_natureza_operacao'),
            'transporte' => self::transporte(),
            'info_complementar' => Settings::get('fiscal_info_complementar'),
            'csc_id' => Settings::get('fiscal_csc_id', ''),
            'csc_definido' => Settings::get('fiscal_csc_token', '') !== '',
            'aut_xml' => Settings::get('fiscal_aut_xml', ''),
            'resp_tec_cnpj' => Settings::get('fiscal_resp_tec_cnpj', ''),
            'resp_tec_contato' => Settings::get('fiscal_resp_tec_contato', ''),
            'resp_tec_email' => Settings::get('fiscal_resp_tec_email', ''),
            'resp_tec_fone' => Settings::get('fiscal_resp_tec_fone', ''),
            'simulacao_rejeicao' => Settings::get('fiscal_simulacao_rejeicao', ''),
        ];
    }

    /**
     * Grava as preferências da emissão (exceto ambiente, que tem confirmação própria).
     * @param array<string,mixed> $in
     */
    public static function salvar(array $in): void
    {
        self::exigirPermissao();
        $e = [];
        $natureza = Texto::limpar((string) ($in['natureza_operacao'] ?? ''), 0);
        if (mb_strlen($natureza) < 3 || mb_strlen($natureza) > 60) {
            $e['natureza_operacao'] = 'Informe a natureza da operação (3 a 60 caracteres), ex.: Venda de produção do estabelecimento.';
        }
        $serieTxt = trim((string) ($in['serie'] ?? ''));
        $serie = ctype_digit($serieTxt) ? (int) $serieTxt : -1;
        if ($serie < 0 || $serie > 889) {
            $e['serie'] = 'Série de 0 a 889 (as séries 890 a 999 são reservadas para nota avulsa e contingência).';
        }
        $proxTxt = trim((string) ($in['proximo_numero'] ?? ''));
        $proximo = ctype_digit($proxTxt) ? (int) $proxTxt : 0;
        $empresaId = Empresa::id();
        $ambiente = self::ambiente();
        if ($proximo < 1 || $proximo > 999_999_999) {
            $e['proximo_numero'] = 'Informe o próximo número da nota (1 a 999.999.999).';
        } elseif ($serie >= 0 && $proximo <= ($ultimo = self::ultimoNumero($empresaId, $serie, $ambiente))) {
            $e['proximo_numero'] = sprintf('A série %d já usou até o número %s. O próximo precisa ser %s ou maior.', $serie, number_format($ultimo, 0, ',', '.'), number_format($ultimo + 1, 0, ',', '.'));
        }
        $transporte = (string) ($in['transporte'] ?? '');
        if (!isset(self::TRANSPORTES[$transporte])) {
            $e['transporte'] = 'Escolha como a nota é transmitida.';
        } elseif ($transporte === 'simulado' && $ambiente === 1) {
            $e['transporte'] = 'Em produção a transmissão precisa ser real. Volte para homologação antes de usar a SEFAZ simulada.';
        }
        $info = trim((string) ($in['info_complementar'] ?? ''));
        if (mb_strlen($info) > 2000) {
            $e['info_complementar'] = 'Use no máximo 2.000 caracteres.';
        }
        $cscId = trim((string) ($in['csc_id'] ?? ''));
        if ($cscId !== '' && !preg_match('/^\d{1,6}$/', $cscId)) {
            $e['csc_id'] = 'O identificador do CSC tem até 6 dígitos (ex.: 000001).';
        }
        $cscToken = trim((string) ($in['csc_token'] ?? ''));
        if ($cscToken !== '' && !preg_match('/^[A-Za-z0-9]{16,36}$/', $cscToken)) {
            $e['csc_token'] = 'O CSC tem de 16 a 36 letras e números (copie do portal da SEFAZ).';
        }
        $aut = [];
        foreach (preg_split('/[\s,;]+/', (string) ($in['aut_xml'] ?? '')) ?: [] as $doc) {
            $d = Texto::digitos($doc);
            if ($d === '') {
                continue;
            }
            if (!(strlen($d) === 14 ? Validator::cnpj($d) : (strlen($d) === 11 && Validator::cpf($d)))) {
                $e['aut_xml'] = 'CPF/CNPJ inválido na lista de autorizados: ' . $doc . '.';
                break;
            }
            $aut[$d] = $d;
        }
        if (count($aut) > 10) {
            $e['aut_xml'] = 'A NF-e aceita no máximo 10 CPF/CNPJ autorizados a baixar o XML.';
        }
        $rt = [
            'cnpj' => Texto::digitos((string) ($in['resp_tec_cnpj'] ?? '')), 'contato' => trim((string) ($in['resp_tec_contato'] ?? '')),
            'email' => trim((string) ($in['resp_tec_email'] ?? '')), 'fone' => Texto::digitos((string) ($in['resp_tec_fone'] ?? '')),
        ];
        if (implode('', $rt) !== '') {
            if (!Validator::cnpj($rt['cnpj'])) {
                $e['resp_tec_cnpj'] = 'CNPJ do responsável técnico inválido.';
            }
            if (mb_strlen($rt['contato']) < 2) {
                $e['resp_tec_contato'] = 'Informe o nome do contato.';
            }
            if (!Validator::email($rt['email'])) {
                $e['resp_tec_email'] = 'E-mail inválido.';
            }
            if (strlen($rt['fone']) < 10 || strlen($rt['fone']) > 12) {
                $e['resp_tec_fone'] = 'Telefone com DDD (10 a 12 dígitos).';
            }
        }
        $sim = trim((string) ($in['simulacao_rejeicao'] ?? ''));
        if ($sim !== '' && !isset(Rejeicoes::simulaveis()[(int) $sim])) {
            $e['simulacao_rejeicao'] = 'Escolha um dos códigos da lista.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        $antes = self::dados();
        $valores = [
            'fiscal_natureza_operacao' => $natureza, 'fiscal_serie' => (string) $serie, 'fiscal_transporte' => $transporte,
            'fiscal_info_complementar' => $info, 'fiscal_csc_id' => $cscId, 'fiscal_aut_xml' => implode(',', $aut),
            'fiscal_resp_tec_cnpj' => $rt['cnpj'], 'fiscal_resp_tec_contato' => mb_substr($rt['contato'], 0, 60),
            'fiscal_resp_tec_email' => mb_substr($rt['email'], 0, 60), 'fiscal_resp_tec_fone' => $rt['fone'],
            'fiscal_simulacao_rejeicao' => $transporte === 'simulado' ? $sim : '',
        ];
        DB::tx(static function () use ($valores, $cscToken, $serie, $proximo, $empresaId, $ambiente, $antes): void {
            Settings::setMany($valores);
            if ($cscToken !== '') {
                Settings::set('fiscal_csc_token', Crypto::encrypt($cscToken));
            }
            $seq = self::sequencia($serie, $ambiente);
            if (Numeracao::espiar($seq, $empresaId) !== $proximo) {
                Numeracao::definir($seq, $proximo, $empresaId);
            }
            $depois = self::dados();
            Audit::record('configuracoes', 'fiscal', 'EDITAR', self::paraAuditoria($antes), self::paraAuditoria($depois) + ($cscToken !== '' ? ['csc' => 'alterado'] : []), null, $empresaId);
        });
    }

    /**
     * Troca o ambiente. Produção exige confirmação digitada ("PRODUÇÃO"), emitente completo, certificado válido e transmissão real.
     */
    public static function alterarAmbiente(int $ambiente, string $confirmacao): void
    {
        self::exigirPermissao();
        if (!in_array($ambiente, [1, 2], true)) {
            throw ValidationException::one('ambiente', 'Ambiente inválido.');
        }
        $atual = self::ambiente();
        if ($ambiente === $atual) {
            return;
        }
        if ($ambiente === 1) {
            if (strtoupper(Str::ascii(trim($confirmacao))) !== 'PRODUCAO') {
                throw ValidationException::one('confirmacao', 'Para ligar a produção, digite PRODUÇÃO no campo de confirmação.');
            }
            $falta = array_column(self::pendenciasEmitente(self::emitente()), 'texto');
            $cert = Certificado::info();
            if ($cert === null || $cert['vencido']) {
                $falta[] = 'Instale um certificado A1 válido.';
            }
            if (self::transporte() !== 'real') {
                $falta[] = 'Mude a transmissão para "SEFAZ real".';
            }
            if ($falta) {
                throw ValidationException::one('confirmacao', 'Antes de emitir em produção: ' . implode(' ', $falta));
            }
        }
        DB::tx(static function () use ($ambiente, $atual): void {
            Settings::set('fiscal_ambiente', (string) $ambiente);
            Audit::record('configuracoes', 'fiscal_ambiente', 'EDITAR', ['ambiente' => Tabelas::AMBIENTES[$atual]], ['ambiente' => Tabelas::AMBIENTES[$ambiente]],
                $ambiente === 1 ? 'Emissão em produção ligada (notas com validade fiscal)' : 'Emissão voltou para homologação', Empresa::id());
        });
    }

    /** Emitente: a empresa/filial ativa. @return array<string,mixed> */
    public static function emitente(?int $empresaId = null): array
    {
        return DB::one('SELECT * FROM empresas_unidades WHERE id = ?', [$empresaId ?? Empresa::id()]) ?? [];
    }

    /**
     * O que falta no cadastro do emitente para emitir.
     * @param array<string,mixed> $e
     * @return list<array{campo:string,texto:string}>
     */
    public static function pendenciasEmitente(array $e): array
    {
        $p = [];
        $add = static function (string $campo, string $texto) use (&$p): void {
            $p[] = ['campo' => $campo, 'texto' => $texto];
        };
        if (!Validator::cnpj((string) ($e['cnpj'] ?? ''))) {
            $add('cnpj', 'CNPJ do emitente');
        }
        if (mb_strlen(trim((string) ($e['razao_social'] ?? ''))) < 2) {
            $add('razao_social', 'Razão social');
        }
        if (!self::ieValida((string) ($e['ie'] ?? ''))) {
            $add('ie', 'Inscrição estadual');
        }
        if (!in_array((int) ($e['crt'] ?? 0), [1, 2, 3, 4], true)) {
            $add('crt', 'Regime tributário (CRT)');
        }
        foreach (['logradouro' => 'Logradouro', 'numero' => 'Número', 'bairro' => 'Bairro', 'cidade' => 'Cidade'] as $c => $rot) {
            if (trim((string) ($e[$c] ?? '')) === '') {
                $add($c, $rot);
            }
        }
        if (!Validator::uf((string) ($e['uf'] ?? ''))) {
            $add('uf', 'UF');
        }
        if (!preg_match('/^\d{8}$/', (string) ($e['cep'] ?? ''))) {
            $add('cep', 'CEP');
        }
        if (!Municipios::valido((string) ($e['codigo_municipio'] ?? ''), (string) ($e['uf'] ?? ''))) {
            $add('codigo_municipio', 'Código IBGE do município');
        }
        return $p;
    }

    /**
     * Completa os dados fiscais do emitente (empresa/filial ativa).
     * @param array<string,mixed> $in
     */
    public static function salvarEmitente(array $in, ?int $versao = null): void
    {
        self::exigirPermissao();
        $id = Empresa::id();
        $e = [];
        $s = static fn (string $k, int $max): string => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
        $razao = $s('razao_social', 160);
        if (mb_strlen($razao) < 2) {
            $e['razao_social'] = 'Informe a razão social.';
        }
        $cnpj = Texto::digitos((string) ($in['cnpj'] ?? ''));
        if (!Validator::cnpj($cnpj)) {
            $e['cnpj'] = 'CNPJ inválido.';
        } elseif (DB::val('SELECT 1 FROM empresas_unidades WHERE cnpj = ? AND id <> ?', [$cnpj, $id])) {
            $e['cnpj'] = 'Este CNPJ já está em outra empresa ou filial do grupo.';
        }
        $ieIn = strtoupper(trim((string) ($in['ie'] ?? '')));
        $ie = $ieIn === 'ISENTO' ? 'ISENTO' : Texto::digitos($ieIn);
        if (!self::ieValida($ie)) {
            $e['ie'] = 'Inscrição estadual: só números (2 a 14 dígitos) ou ISENTO.';
        }
        $crt = (int) ($in['crt'] ?? 0);
        if (!isset(Tabelas::CRT[$crt])) {
            $e['crt'] = 'Escolha o regime tributário.';
        }
        $cnae = Texto::digitos((string) ($in['cnae'] ?? ''));
        if ($cnae !== '' && strlen($cnae) !== 7) {
            $e['cnae'] = 'O CNAE tem 7 dígitos.';
        }
        $im = $s('im', 20);
        if ($im !== '' && $cnae === '') {
            $e['cnae'] = 'Com inscrição municipal, informe também o CNAE principal.';
        }
        $cep = Texto::digitos((string) ($in['cep'] ?? ''));
        if (strlen($cep) !== 8) {
            $e['cep'] = 'CEP com 8 dígitos.';
        }
        foreach (['logradouro' => 'o logradouro', 'numero' => 'o número (ou S/N)', 'bairro' => 'o bairro', 'cidade' => 'a cidade'] as $c => $rot) {
            if (mb_strlen($s($c, 160)) < 1) {
                $e[$c] = 'Informe ' . $rot . '.';
            }
        }
        $uf = strtoupper($s('uf', 2));
        if (!Validator::uf($uf)) {
            $e['uf'] = 'Escolha a UF.';
        }
        $ibge = Texto::digitos((string) ($in['codigo_municipio'] ?? ''));
        if ($ibge === '' && !isset($e['cidade']) && !isset($e['uf'])) {
            $ibge = (string) Municipios::codigo($s('cidade', 80), $uf);
        }
        if (!isset($e['uf']) && !Municipios::valido($ibge, $uf)) {
            $e['codigo_municipio'] = $ibge === ''
                ? 'Cidade não encontrada na tabela do IBGE para a UF ' . $uf . '. Confira a grafia ou informe o código de 7 dígitos.'
                : 'Código IBGE ' . $ibge . ' não existe ou não é da UF ' . $uf . '.';
        }
        $fone = Texto::digitos((string) ($in['telefone'] ?? ''));
        if ($fone !== '' && (strlen($fone) < 10 || strlen($fone) > 11)) {
            $e['telefone'] = 'Telefone com DDD (10 ou 11 dígitos).';
        }
        $email = $s('email', 190);
        if ($email !== '' && !Validator::email($email)) {
            $e['email'] = 'E-mail inválido.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os dados do emitente.');
        }
        Repo::update('empresas_unidades', $id, [
            'razao_social' => $razao, 'cnpj' => $cnpj, 'ie' => $ie, 'im' => $im ?: null, 'cnae' => $cnae ?: null, 'crt' => $crt,
            'cep' => $cep, 'logradouro' => $s('logradouro', 160), 'numero' => $s('numero', 20), 'complemento' => $s('complemento', 80) ?: null,
            'bairro' => $s('bairro', 80), 'cidade' => Municipios::nome($ibge) ?? $s('cidade', 80), 'uf' => $uf, 'codigo_municipio' => $ibge,
            'telefone' => $fone ?: null, 'email' => $email ?: null,
        ], $versao, 'EDITAR', 'Dados fiscais do emitente (Fiscal › Configurações)');
    }

    /** IE só com dígitos (2 a 14) ou ISENTO. */
    public static function ieValida(string $ie): bool
    {
        return $ie === 'ISENTO' || preg_match('/^\d{2,14}$/', $ie) === 1;
    }

    /** @param array<string,mixed> $d @return array<string,mixed> */
    private static function paraAuditoria(array $d): array
    {
        unset($d['ultimo_numero'], $d['csc_definido']);
        return $d;
    }

    public static function exigirPermissao(): void
    {
        if (!Auth::sistema() && !Auth::can('fiscal.configurar')) {
            throw new HttpException(403, 'Seu perfil não pode alterar as configurações fiscais.');
        }
    }
}
