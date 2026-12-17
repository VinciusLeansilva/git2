<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\Settings;
use Erp\Core\Validator;

/**
 * Primeiro acesso: cria perfis, empresa principal, administrador e os cadastros básicos
 * (plano de contas gerencial, centros de custo, formas de pagamento, depósito...).
 */
final class Instalacao
{
    public static function pendente(): bool
    {
        try {
            return (int) DB::val('SELECT COUNT(*) FROM usuarios') === 0;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,string>
     */
    public static function validar(array $in): array
    {
        $e = [];
        $empresa = trim((string) ($in['empresa_nome'] ?? ''));
        if ($empresa === '' || mb_strlen($empresa) > 120) {
            $e['empresa_nome'] = 'Informe o nome da empresa (até 120 caracteres).';
        }
        $cnpj = preg_replace('/\D/', '', (string) ($in['empresa_cnpj'] ?? '')) ?? '';
        if ($cnpj !== '' && !Validator::cnpj($cnpj)) {
            $e['empresa_cnpj'] = 'CNPJ inválido.';
        }
        $nome = trim((string) ($in['nome'] ?? ''));
        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 120) {
            $e['nome'] = 'Informe seu nome completo.';
        }
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        if (!Validator::email($email)) {
            $e['email'] = 'Informe um e-mail válido.';
        }
        $senha = (string) ($in['senha'] ?? '');
        if (($p = Auth::passwordProblem($senha, $email, $nome)) !== null) {
            $e['senha'] = $p;
        }
        return $e;
    }

    /** @param array<string,mixed> $d */
    public static function executar(array $d): int
    {
        return DB::tx(static function () use ($d): int {
            if ((int) DB::val('SELECT COUNT(*) FROM usuarios FOR UPDATE') > 0) {
                throw new \Erp\Core\HttpException(409, 'O sistema já foi instalado.');
            }
            Perfis::sincronizar();
            $cnpj = preg_replace('/\D/', '', (string) $d['empresa_cnpj']) ?: null;
            $empresaId = DB::insert('empresas_unidades', [
                'tipo' => 'EMPRESA',
                'nome' => trim((string) $d['empresa_nome']),
                'razao_social' => trim((string) $d['empresa_nome']),
                'cnpj' => $cnpj,
                'crt' => 1,
            ]);
            $userId = DB::insert('usuarios', [
                'nome' => trim((string) $d['nome']),
                'email' => mb_strtolower(trim((string) $d['email'])),
                'senha_hash' => Crypto::hashPassword((string) $d['senha']),
                'perfil' => 'ADMINISTRADOR',
                'todas_empresas' => 1,
                'senha_alterada_em' => DB::now(),
            ]);
            Auth::actingAs($userId);
            Empresa::set($empresaId);
            Audit::record('empresas_unidades', $empresaId, 'CRIAR', null, ['nome' => $d['empresa_nome'], 'cnpj' => $cnpj], 'Instalação do sistema', $empresaId);
            Audit::record('usuarios', $userId, 'CRIAR', null, ['nome' => $d['nome'], 'email' => $d['email'], 'perfil' => 'ADMINISTRADOR'], 'Instalação do sistema', $empresaId);
            if (class_exists(\Erp\Domain\Seeds::class)) {
                \Erp\Domain\Seeds::basico($empresaId);
                if (!empty($d['dados_exemplo'])) {
                    \Erp\Domain\Seeds::demonstracao($empresaId);
                }
            }
            Settings::set('instalado_em', DB::now());
            return $userId;
        });
    }
}
