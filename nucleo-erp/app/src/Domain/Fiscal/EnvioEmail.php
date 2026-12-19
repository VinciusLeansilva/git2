<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\App;
use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Mailer;
use Erp\Core\ValidationException;
use Erp\Core\Validator;
use Erp\Platform\Audit;
use Erp\Platform\Auth;

/**
 * Envio do XML e do DANFE ao destinatário pela fila de e-mail. O Mailer não anexa arquivos: o e-mail leva links assinados
 * (HMAC, validade de 60 dias) que abrem o XML autorizado e o DANFE sem login.
 */
final class EnvioEmail
{
    public const VALIDADE_DIAS = 60;
    private const PROPOSITO = 'nfe-publica';

    /** @param array<string,mixed> $n */
    public static function link(array $n, string $tipo, ?int $expira = null): string
    {
        $expira ??= time() + self::VALIDADE_DIAS * 86400;
        $sig = Crypto::sign(self::dados((int) $n['id'], (string) $n['chave'], $expira), self::PROPOSITO);
        return App::url('/nfe/' . (int) $n['id'] . '/' . $expira . '/' . $sig . '/' . ($tipo === 'danfe' ? 'danfe' : 'xml'));
    }

    /** Nota de um link público válido (assinatura e validade), ou 404/410. @return array<string,mixed> */
    public static function notaDoLink(int $id, int $expira, string $sig): array
    {
        $n = DB::one("SELECT * FROM nfes WHERE id = ? AND status IN ('AUTORIZADA','CANCELADA')", [$id]);
        if (!$n || !preg_match('/^[a-f0-9]{64}$/', $sig) || !Crypto::verify(self::dados($id, (string) $n['chave'], $expira), $sig, self::PROPOSITO)) {
            throw new HttpException(404, 'Link inválido.');
        }
        if ($expira < time()) {
            throw new HttpException(410, 'Este link expirou. Peça um novo envio a quem emitiu a nota.');
        }
        return $n;
    }

    /** @return array{para:string} */
    public static function enviar(int $nfeId, string $email): array
    {
        if (!Auth::sistema() && !Auth::can('fiscal.emitir')) {
            throw new HttpException(403, 'Seu perfil não pode enviar notas por e-mail.');
        }
        $n = Emissor::nota($nfeId);
        if ($n['status'] !== 'AUTORIZADA') {
            throw new HttpException(409, 'Só notas autorizadas são enviadas ao cliente.');
        }
        $email = trim($email);
        if ($email === '') {
            $p = $n['destinatario_id'] ? DB::one('SELECT email, email_nfe FROM parceiros WHERE id = ?', [(int) $n['destinatario_id']]) : null;
            $email = trim((string) (($p['email_nfe'] ?? '') ?: ($p['email'] ?? '')));
        }
        $lista = array_values(array_filter(array_map('trim', explode(',', $email))));
        if (!$lista || count($lista) > 3 || array_filter($lista, static fn (string $e): bool => !Validator::email($e))) {
            throw ValidationException::one('email', 'Informe até 3 e-mails válidos separados por vírgula (o cadastro do cliente não tem e-mail para NF-e).');
        }
        $emit = Configuracao::emitente((int) $n['empresa_id']);
        $nome = (string) ($emit['razao_social'] ?: $emit['nome']);
        $dest = $n['destinatario_id'] ? (string) DB::val('SELECT nome FROM parceiros WHERE id = ?', [(int) $n['destinatario_id']]) : '';
        $assunto = sprintf('NF-e nº %s de %s', number_format((int) $n['numero'], 0, ',', '.'), $nome);
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $html = '<p>Olá' . ($dest !== '' ? ', ' . $h($dest) : '') . '.</p>'
            . '<p>Segue a Nota Fiscal Eletrônica nº <strong>' . (int) $n['numero'] . '</strong>, série ' . (int) $n['serie'] . ', emitida em '
            . $h(date('d/m/Y', (int) strtotime((string) $n['data_emissao']))) . ' no valor de <strong>R$ ' . $h(money($n['valor_total'], false)) . '</strong>.</p>'
            . '<p>Chave de acesso: <code>' . $h(Chave::formatar((string) $n['chave'])) . '</code></p>'
            . '<p><a href="' . $h(self::link($n, 'xml')) . '">Baixar o XML da NF-e</a> &middot; <a href="' . $h(self::link($n, 'danfe')) . '">Abrir o DANFE para imprimir</a></p>'
            . '<p style="color:#666;font-size:12px">Os links valem por ' . self::VALIDADE_DIAS . ' dias. Guarde o XML: ele é o documento fiscal válido.'
            . ((int) $n['ambiente'] === 2 ? ' Esta nota foi emitida em ambiente de homologação e não tem valor fiscal.' : '') . '</p>'
            . '<p>' . $h($nome) . '</p>';
        DB::tx(static function () use ($lista, $dest, $assunto, $html, $n): void {
            foreach ($lista as $para) {
                Mailer::queue($para, $dest ?: null, $assunto, $html, 'nfe');
            }
            DB::update('nfes', ['email_enviado_em' => DB::now(), 'email_enviado_para' => mb_substr(implode(', ', $lista), 0, 190)], 'id = ?', [(int) $n['id']]);
            Audit::record('nfes', (int) $n['id'], 'ENVIAR', null, ['email' => implode(', ', $lista)], null, (int) $n['empresa_id']);
        });
        return ['para' => implode(', ', $lista)];
    }

    private static function dados(int $id, string $chave, int $expira): string
    {
        return $id . '|' . $chave . '|' . $expira;
    }
}
