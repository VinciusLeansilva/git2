<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Repo;

/**
 * Certificado digital A1 (arquivo .pfx/.p12 + senha). O arquivo fica em storage/private/certificados,
 * a senha é cifrada (Settings/Crypto) e os dados públicos (titular, CNPJ, validade) ficam nas configurações
 * para a tela e para o alerta de vencimento (Alertas::certificado).
 */
final class Certificado
{
    public const TAMANHO_MAX = 64 * 1024;

    private const CHAVES = ['fiscal_certificado_arquivo', 'fiscal_certificado_senha', 'fiscal_certificado_validade', 'fiscal_certificado_inicio',
        'fiscal_certificado_titular', 'fiscal_certificado_cnpj', 'fiscal_certificado_emissor', 'fiscal_certificado_serial', 'fiscal_certificado_instalado_em'];

    /** @var array{arquivo:string,pkey:\OpenSSLAsymmetricKey,cert:string,info:array<string,mixed>}|null */
    private static ?array $carregado = null;

    /**
     * Abre o PFX em memória e devolve os dados do certificado (não grava nada).
     * @return array{titular:string,cnpj:?string,cpf:?string,emissor:string,serial:string,valido_de:string,valido_ate:string,autoassinado:bool,pfx:string,cert:string}
     */
    public static function ler(string $pfx, string $senha): array
    {
        if ($pfx === '' || strlen($pfx) > self::TAMANHO_MAX || $pfx[0] !== "\x30") {
            throw ValidationException::one('certificado', 'O arquivo não parece um certificado A1 (.pfx ou .p12). Exporte-o novamente com a chave privada.');
        }
        if ($senha === '') {
            throw ValidationException::one('senha', 'Informe a senha do certificado.');
        }
        $certs = [];
        while (openssl_error_string() !== false) {
            // limpa a fila de erros do OpenSSL
        }
        if (!openssl_pkcs12_read($pfx, $certs, $senha)) {
            $erro = self::errosOpenssl();
            if (str_contains($erro, 'mac verify failure') || str_contains($erro, 'invalid password')) {
                throw ValidationException::one('senha', 'Senha do certificado incorreta. Confira maiúsculas e minúsculas.');
            }
            $convertido = self::converterLegado($pfx, $senha);
            if ($convertido === null) {
                throw ValidationException::one('certificado', 'Não foi possível abrir o certificado: confira a senha ou exporte o arquivo novamente (com a chave privada).');
            }
            [$pfx, $certs] = $convertido;
        }
        if (empty($certs['cert']) || empty($certs['pkey'])) {
            throw ValidationException::one('certificado', 'O arquivo não traz a chave privada. Exporte o certificado A1 marcando "exportar a chave privada".');
        }
        $x = openssl_x509_parse((string) $certs['cert']);
        if (!is_array($x)) {
            throw ValidationException::one('certificado', 'Certificado ilegível.');
        }
        $cn = (string) (is_array($x['subject']['CN'] ?? null) ? end($x['subject']['CN']) : ($x['subject']['CN'] ?? ''));
        $san = (string) ($x['extensions']['subjectAltName'] ?? '');
        $cnpj = null;
        if (preg_match('/2\.16\.76\.1\.3\.3\D{0,8}(\d{14})/', $san, $m) || preg_match('/:(\d{14})\s*$/', $cn, $m) || preg_match('/(?<!\d)(\d{14})(?!\d)/', $cn, $m)) {
            $cnpj = $m[1];
        }
        $cpf = $cnpj === null && preg_match('/:(\d{11})\s*$/', $cn, $m) ? $m[1] : null;
        $emissor = (string) (is_array($x['issuer']['CN'] ?? null) ? end($x['issuer']['CN']) : ($x['issuer']['CN'] ?? ($x['issuer']['O'] ?? '')));
        return [
            'titular' => trim((string) preg_replace('/:\d{11,14}\s*$/', '', $cn)) ?: $cn,
            'cnpj' => $cnpj,
            'cpf' => $cpf,
            'emissor' => $emissor,
            'serial' => (string) ($x['serialNumberHex'] ?? $x['serialNumber'] ?? ''),
            'valido_de' => date('Y-m-d H:i:s', (int) $x['validFrom_time_t']),
            'valido_ate' => date('Y-m-d H:i:s', (int) $x['validTo_time_t']),
            'autoassinado' => ($x['subject'] ?? null) == ($x['issuer'] ?? null),
            'pfx' => $pfx,
            'cert' => (string) $certs['cert'],
        ];
    }

    /**
     * Instala o certificado enviado pela tela (upload de .pfx/.p12).
     * @param array<string,mixed> $upload item de $_FILES
     * @return array<string,mixed> dados do certificado instalado
     */
    public static function instalarUpload(array $upload, string $senha): array
    {
        $erro = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($erro === UPLOAD_ERR_NO_FILE) {
            throw ValidationException::one('certificado', 'Escolha o arquivo do certificado (.pfx ou .p12).');
        }
        if ($erro === UPLOAD_ERR_INI_SIZE || $erro === UPLOAD_ERR_FORM_SIZE || (int) ($upload['size'] ?? 0) > self::TAMANHO_MAX) {
            throw ValidationException::one('certificado', 'Arquivo grande demais para um certificado A1 (máximo 64 KB).');
        }
        $tmp = (string) ($upload['tmp_name'] ?? '');
        if ($erro !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
            throw ValidationException::one('certificado', 'O envio do arquivo falhou. Tente novamente.');
        }
        $nome = (string) ($upload['name'] ?? '');
        if (!preg_match('/\.(pfx|p12)$/i', $nome)) {
            throw ValidationException::one('certificado', 'Envie o arquivo .pfx ou .p12 do certificado A1.');
        }
        return self::instalar((string) file_get_contents($tmp), $senha);
    }

    /** @return array<string,mixed> */
    public static function instalar(string $pfx, string $senha): array
    {
        self::exigirPermissao();
        $info = self::ler($pfx, $senha);
        if (strtotime($info['valido_ate']) < time()) {
            throw ValidationException::one('certificado', 'Este certificado venceu em ' . date('d/m/Y', (int) strtotime($info['valido_ate'])) . '. Envie o certificado renovado.');
        }
        if (strtotime($info['valido_de']) > time() + 86400) {
            throw ValidationException::one('certificado', 'Este certificado só passa a valer em ' . date('d/m/Y', (int) strtotime($info['valido_de'])) . '.');
        }
        if ($info['cnpj'] === null) {
            throw ValidationException::one('certificado', 'O certificado não traz CNPJ. Para emitir NF-e use um e-CNPJ A1 da empresa.');
        }
        $emitente = Configuracao::emitente();
        $cnpjEmit = (string) ($emitente['cnpj'] ?? '');
        if ($cnpjEmit !== '' && substr($cnpjEmit, 0, 8) !== substr($info['cnpj'], 0, 8)) {
            throw ValidationException::one('certificado', sprintf(
                'O certificado é do CNPJ %s, de outra empresa (o emitente é %s). A SEFAZ recusaria as notas (rejeição 213).',
                doc_fmt($info['cnpj']), doc_fmt($cnpjEmit)
            ));
        }
        $antes = self::info();
        $arquivoAntigo = Settings::get('fiscal_certificado_arquivo');
        $arquivo = 'certificados/a1-' . bin2hex(random_bytes(10)) . '.pfx';
        Arquivos::gravar($arquivo, $info['pfx']);
        try {
            DB::tx(static function () use ($arquivo, $senha, $info, $antes): void {
                Settings::setMany([
                    'fiscal_certificado_arquivo' => $arquivo,
                    'fiscal_certificado_senha' => $senha,
                    'fiscal_certificado_validade' => $info['valido_ate'],
                    'fiscal_certificado_inicio' => $info['valido_de'],
                    'fiscal_certificado_titular' => mb_substr($info['titular'], 0, 200),
                    'fiscal_certificado_cnpj' => (string) $info['cnpj'],
                    'fiscal_certificado_emissor' => mb_substr($info['emissor'], 0, 200),
                    'fiscal_certificado_serial' => mb_substr($info['serial'], 0, 80),
                    'fiscal_certificado_instalado_em' => DB::now(),
                ]);
                Audit::record('configuracoes', 'fiscal_certificado', $antes ? 'EDITAR' : 'CRIAR', $antes ? self::resumoAuditoria($antes) : null,
                    self::resumoAuditoria(self::info() ?? []), 'Certificado digital A1 instalado');
            });
        } catch (\Throwable $e) {
            Arquivos::remover($arquivo);
            throw $e;
        }
        if ($arquivoAntigo !== '' && $arquivoAntigo !== $arquivo) {
            Arquivos::remover($arquivoAntigo);
        }
        self::$carregado = null;
        return self::info() ?? [];
    }

    public static function remover(string $motivo): void
    {
        self::exigirPermissao();
        $motivo = Repo::motivo($motivo);
        $antes = self::info();
        if ($antes === null) {
            throw new HttpException(409, 'Não há certificado instalado.');
        }
        $arquivo = Settings::get('fiscal_certificado_arquivo');
        DB::tx(static function () use ($antes, $motivo): void {
            Settings::setMany(array_fill_keys(self::CHAVES, ''));
            Audit::record('configuracoes', 'fiscal_certificado', 'INATIVAR', self::resumoAuditoria($antes), null, $motivo);
        });
        Arquivos::remover($arquivo);
        self::$carregado = null;
    }

    /**
     * Dados públicos do certificado instalado (sem chave privada), ou null.
     * @return array{titular:string,cnpj:string,emissor:string,serial:string,valido_de:string,valido_ate:string,instalado_em:string,dias:int,vencido:bool,arquivo_ok:bool}|null
     */
    public static function info(): ?array
    {
        $arquivo = Settings::get('fiscal_certificado_arquivo');
        $validade = Settings::get('fiscal_certificado_validade');
        if ($arquivo === '' || $validade === '') {
            return null;
        }
        $dias = (int) floor((strtotime(substr($validade, 0, 10)) - strtotime(date('Y-m-d'))) / 86400);
        return [
            'titular' => Settings::get('fiscal_certificado_titular'),
            'cnpj' => Settings::get('fiscal_certificado_cnpj'),
            'emissor' => Settings::get('fiscal_certificado_emissor'),
            'serial' => Settings::get('fiscal_certificado_serial'),
            'valido_de' => Settings::get('fiscal_certificado_inicio'),
            'valido_ate' => $validade,
            'instalado_em' => Settings::get('fiscal_certificado_instalado_em'),
            'dias' => $dias,
            'vencido' => strtotime($validade) < time(),
            'arquivo_ok' => Arquivos::existe($arquivo),
        ];
    }

    /**
     * Chave privada e certificado para assinar e transmitir.
     * @return array{pkey:\OpenSSLAsymmetricKey,cert:string,info:array<string,mixed>}
     */
    public static function carregar(): array
    {
        $arquivo = Settings::get('fiscal_certificado_arquivo');
        if (self::$carregado !== null && self::$carregado['arquivo'] === $arquivo) {
            return self::$carregado;
        }
        $info = self::info();
        if ($info === null) {
            throw new HttpException(409, 'Instale o certificado digital A1 em Fiscal › Configurações antes de emitir.');
        }
        if ($info['vencido']) {
            throw new HttpException(409, 'O certificado digital venceu em ' . date('d/m/Y', (int) strtotime($info['valido_ate'])) . '. Instale o certificado renovado em Fiscal › Configurações.');
        }
        $pfx = Arquivos::ler($arquivo);
        $certs = [];
        if ($pfx === null || !openssl_pkcs12_read($pfx, $certs, Settings::get('fiscal_certificado_senha'))) {
            throw new HttpException(409, 'Não foi possível abrir o certificado instalado. Envie o arquivo .pfx e a senha novamente em Fiscal › Configurações.');
        }
        $pkey = openssl_pkey_get_private((string) $certs['pkey']);
        if ($pkey === false) {
            throw new HttpException(409, 'A chave privada do certificado está ilegível. Reinstale o certificado.');
        }
        return self::$carregado = ['arquivo' => $arquivo, 'pkey' => $pkey, 'cert' => (string) $certs['cert'], 'info' => $info];
    }

    /** Esquece o certificado carregado (troca de configuração nos testes). */
    public static function limparCache(): void
    {
        self::$carregado = null;
    }

    /**
     * PFX com algoritmos antigos (RC2/3DES) que o OpenSSL 3 não abre sem o provedor "legacy":
     * converte com o openssl da máquina e regrava com algoritmos atuais (AES-256).
     * @return array{0:string,1:array<string,mixed>}|null
     */
    private static function converterLegado(string $pfx, string $senha): ?array
    {
        if (!function_exists('proc_open') || !is_executable('/usr/bin/openssl')) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'pfx');
        if ($tmp === false) {
            return null;
        }
        try {
            chmod($tmp, 0600);
            file_put_contents($tmp, $pfx);
            $proc = proc_open(['/usr/bin/openssl', 'pkcs12', '-in', $tmp, '-nodes', '-legacy', '-passin', 'env:ERP_PFX_SENHA'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ERP_PFX_SENHA' => $senha]);
            if (!is_resource($proc)) {
                return null;
            }
            $pem = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0) {
                return null;
            }
        } finally {
            @unlink($tmp);
        }
        if (!preg_match('/-----BEGIN (?:RSA |ENCRYPTED )?PRIVATE KEY-----.+?-----END (?:RSA |ENCRYPTED )?PRIVATE KEY-----/s', $pem, $k)) {
            return null;
        }
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $c);
        $pkey = openssl_pkey_get_private($k[0]);
        if ($pkey === false) {
            return null;
        }
        $cert = null;
        $extras = [];
        foreach ($c[0] as $pemCert) {
            if ($cert === null && openssl_x509_check_private_key($pemCert, $pkey)) {
                $cert = $pemCert;
            } else {
                $extras[] = $pemCert;
            }
        }
        $novo = '';
        if ($cert === null || !openssl_pkcs12_export($cert, $novo, $pkey, $senha, $extras ? ['extracerts' => $extras] : [])) {
            return null;
        }
        $certs = [];
        return openssl_pkcs12_read($novo, $certs, $senha) ? [$novo, $certs] : null;
    }

    private static function errosOpenssl(): string
    {
        $erros = [];
        while (($e = openssl_error_string()) !== false) {
            $erros[] = $e;
        }
        return strtolower(implode(' | ', $erros));
    }

    /** @param array<string,mixed> $i @return array<string,mixed> */
    private static function resumoAuditoria(array $i): array
    {
        return array_intersect_key($i, array_flip(['titular', 'cnpj', 'emissor', 'serial', 'valido_de', 'valido_ate']));
    }

    private static function exigirPermissao(): void
    {
        if (!Auth::sistema() && !Auth::can('fiscal.configurar')) {
            throw new HttpException(403, 'Seu perfil não pode alterar o certificado digital.');
        }
    }
}
