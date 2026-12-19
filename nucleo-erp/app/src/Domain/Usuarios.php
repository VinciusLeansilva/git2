<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Mailer;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Core\Validator;
use Erp\Core\View;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Perms;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Usuários e perfis de acesso: criação com senha provisória, vínculo com empresas, bloqueios, 2FA
 * e a matriz de permissões dos perfis.
 *
 * Regras de segurança (valem para qualquer caminho de gravação):
 * - ninguém concede uma permissão que não tem (perfil, curinga de módulo ou "*");
 * - ninguém altera usuário ou perfil com mais acesso do que o seu;
 * - sempre resta ao menos um usuário ativo com acesso total (Administrador);
 * - ninguém inativa a si mesmo nem troca o próprio perfil.
 */
final class Usuarios
{
    public const PERFIL_ADMIN = 'ADMINISTRADOR';
    private const ALFABETO = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';

    // ------------------------------------------------------------------ usuários

    /**
     * Cria o usuário com senha provisória (troca obrigatória no primeiro acesso) e envia o acesso por e-mail.
     * @param array<string,mixed> $in
     * @return array{id:int,senha:string,email_id:int}
     */
    public static function criar(array $in): array
    {
        $d = self::normalizar($in, null);
        $senha = self::senhaProvisoria();
        $id = DB::tx(static function () use ($d, $senha): int {
            $empresas = $d['_empresas'];
            unset($d['_empresas']);
            $id = Repo::insert('usuarios', $d + ['senha_hash' => Crypto::hashPassword($senha), 'deve_trocar_senha' => 1]);
            self::gravarEmpresas($id, $empresas);
            return $id;
        });
        $emailId = self::enviarAcesso($id, 'novo');
        return ['id' => $id, 'senha' => $senha, 'email_id' => $emailId];
    }

    /** @param array<string,mixed> $in */
    public static function atualizar(int $id, array $in, ?int $versao = null): void
    {
        $atual = self::alvo($id);
        $d = self::normalizar($in, $atual);
        DB::tx(static function () use ($id, $d, $versao): void {
            $empresas = $d['_empresas'];
            unset($d['_empresas']);
            Repo::update('usuarios', $id, $d, $versao);
            self::gravarEmpresas($id, $empresas);
            self::garantirAdministrador();
        });
    }

    public static function inativar(int $id, string $motivo): void
    {
        $u = self::alvo($id);
        if ($id === Auth::id()) {
            throw new HttpException(409, 'Você não pode inativar o próprio acesso. Peça a outro administrador.');
        }
        if (!(int) $u['ativo']) {
            throw new HttpException(409, 'Este usuário já está inativo.');
        }
        DB::tx(static function () use ($id, $motivo): void {
            Repo::inativar('usuarios', $id, $motivo);
            self::garantirAdministrador();
        });
    }

    public static function reativar(int $id, string $motivo): void
    {
        $u = self::alvo($id);
        if ((int) $u['ativo']) {
            throw new HttpException(409, 'Este usuário já está ativo.');
        }
        Repo::reativar('usuarios', $id, $motivo);
    }

    public static function desbloquear(int $id): void
    {
        $u = self::alvo($id);
        if ($u['bloqueado_ate'] === null && (int) $u['falhas_login'] === 0) {
            throw new HttpException(409, 'Este usuário não está bloqueado.');
        }
        DB::tx(static function () use ($id, $u): void {
            DB::exec('UPDATE usuarios SET bloqueado_ate = NULL, falhas_login = 0 WHERE id = ?', [$id]);
            Audit::record('usuarios', $id, 'DESBLOQUEAR', ['bloqueado_ate' => $u['bloqueado_ate'], 'falhas_login' => (int) $u['falhas_login']],
                ['bloqueado_ate' => null, 'falhas_login' => 0]);
        });
    }

    /** Remove a verificação em duas etapas (celular perdido). Exige justificativa, fica na auditoria e avisa o usuário. */
    public static function resetar2fa(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        $u = self::alvo($id);
        if (!(int) $u['tem_2fa']) {
            throw new HttpException(409, 'Este usuário não usa verificação em duas etapas.');
        }
        DB::tx(static function () use ($id, $motivo): void {
            DB::exec('UPDATE usuarios SET totp_secret = NULL WHERE id = ?', [$id]);
            Audit::record('usuarios', $id, 'RESETAR_2FA', ['verificacao_2_etapas' => 'ativa'], ['verificacao_2_etapas' => 'removida'], $motivo);
        });
        self::avisar($u, 'Verificação em duas etapas removida', 'A verificação em duas etapas da sua conta foi removida por ' . Auth::nome()
            . '. Ative de novo em Minha conta › Segurança. Se você não pediu isso, avise o administrador imediatamente.');
    }

    /**
     * Gera nova senha provisória (encerra as sessões abertas do usuário) e envia por e-mail.
     * @return array{senha:string,email_id:int}
     */
    public static function redefinirSenha(int $id, string $motivo): array
    {
        $motivo = Repo::motivo($motivo);
        $u = self::alvo($id);
        if (!(int) $u['ativo']) {
            throw new HttpException(409, 'Reative o usuário antes de redefinir a senha.');
        }
        $senha = self::senhaProvisoria();
        DB::tx(static function () use ($id, $senha, $motivo): void {
            DB::exec('UPDATE usuarios SET senha_hash = ?, deve_trocar_senha = 1, falhas_login = 0, bloqueado_ate = NULL WHERE id = ?',
                [Crypto::hashPassword($senha), $id]);
            Audit::record('usuarios', $id, 'REDEFINIR_SENHA', null, ['senha_provisoria' => 'gerada', 'troca_obrigatoria' => 1], $motivo);
        });
        return ['senha' => $senha, 'email_id' => self::enviarAcesso($id, 'redefinida')];
    }

    /**
     * Usuário para edição/ações, conferindo que quem age tem ao menos o mesmo acesso.
     * @return array<string,mixed>
     */
    public static function alvo(int $id): array
    {
        $u = DB::one('SELECT u.*, (u.totp_secret IS NOT NULL) AS tem_2fa, p.permissoes AS perfil_permissoes
                        FROM usuarios u JOIN perfis p ON p.codigo = u.perfil WHERE u.id = ?', [$id]);
        if (!$u) {
            throw new HttpException(404, 'Usuário não encontrado.');
        }
        if ($id !== Auth::id() && !self::cobre(self::permsAtor(), self::decode((string) $u['perfil_permissoes']))) {
            throw new HttpException(403, 'Este usuário tem acessos que o seu perfil não tem. Só um administrador com acesso igual ou maior pode alterá-lo.');
        }
        unset($u['senha_hash'], $u['totp_secret']);
        return $u;
    }

    /** @return list<int> */
    public static function empresasDe(int $id): array
    {
        return array_map('intval', DB::col('SELECT empresa_id FROM usuarios_empresas WHERE usuario_id = ? ORDER BY empresa_id', [$id]));
    }

    /**
     * @param array<string,mixed> $in
     * @param array<string,mixed>|null $atual
     * @return array<string,mixed>
     */
    private static function normalizar(array $in, ?array $atual): array
    {
        $e = [];
        $id = $atual ? (int) $atual['id'] : 0;
        $proprio = $id > 0 && $id === Auth::id();
        $nome = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['nome'] ?? '')));
        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 120) {
            $e['nome'] = 'Informe o nome completo (3 a 120 caracteres).';
        }
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        if (!Validator::email($email) || mb_strlen($email) > 190) {
            $e['email'] = 'E-mail inválido.';
        } elseif (DB::val('SELECT id FROM usuarios WHERE email = ? AND id <> ?', [$email, $id])) {
            $e['email'] = 'Já existe um usuário com este e-mail.';
        }
        $perfil = (string) ($in['perfil'] ?? '');
        $perfilRow = DB::one('SELECT codigo, permissoes FROM perfis WHERE codigo = ?', [$perfil]);
        if ($proprio && $perfil !== (string) $atual['perfil']) {
            $e['perfil'] = 'Você não pode trocar o próprio perfil. Peça a outro administrador.';
        } elseif (!$perfilRow) {
            $e['perfil'] = 'Escolha o perfil de acesso.';
        } elseif (!self::cobre(self::permsAtor(), self::decode((string) $perfilRow['permissoes']))) {
            $e['perfil'] = 'Este perfil tem permissões que o seu não tem. Você só pode atribuir perfis com acesso igual ou menor que o seu.';
        }

        $todas = !empty($in['todas_empresas']) ? 1 : 0;
        $acessiveis = array_map(static fn (array $r): int => (int) $r['id'], Empresa::acessiveis());
        $podeTodas = Auth::sistema() || Auth::isAdmin() || (int) (Auth::user()['todas_empresas'] ?? 0) === 1;
        if ($todas && !$podeTodas && !($atual && (int) $atual['todas_empresas'] === 1)) {
            $e['empresas'] = 'Só quem tem acesso a todas as empresas pode conceder esse acesso.';
        }
        $empresas = array_values(array_unique(array_filter(array_map('intval', (array) ($in['empresas'] ?? [])), static fn (int $v): bool => $v > 0)));
        $atuais = $atual ? self::empresasDe($id) : [];
        foreach ($empresas as $emp) {
            if (!in_array($emp, $atuais, true) && !in_array($emp, $acessiveis, true) && !Auth::sistema()) {
                $e['empresas'] = 'Você só pode liberar empresas às quais também tem acesso.';
            }
        }
        if (!$todas && !$empresas) {
            $e['empresas'] = 'Marque ao menos uma empresa. Sem empresa vinculada o usuário não consegue trabalhar.';
        }

        $cc = (int) ($in['centro_custo_id'] ?? 0);
        if ($cc > 0 && !DB::val('SELECT 1 FROM centros_custo WHERE id = ? AND ativo = 1', [$cc])) {
            $e['centro_custo_id'] = 'Centro de custo inválido.';
        }
        $pct = static function (string $k, bool $nulo) use ($in, &$e): ?string {
            $txt = trim((string) ($in[$k] ?? ''));
            if ($txt === '') {
                return $nulo ? null : '0.0000';
            }
            $v = Dec::parse(str_replace('%', '', $txt), Dec::PCT);
            if ($v === null || $v < 0 || $v > 1_000_000) {
                $e[$k] = 'Percentual entre 0 e 100.';
                return null;
            }
            return Dec::fromE4($v);
        };
        $desconto = $pct('desconto_max_percentual', true);
        $comissao = $pct('comissao_percentual', false);
        $tel = preg_replace('/\D/', '', (string) ($in['telefone'] ?? '')) ?? '';
        if ($tel !== '' && !Validator::phone($tel)) {
            $e['telefone'] = 'Telefone inválido (DDD + número).';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        return [
            'nome' => $nome, 'email' => $email, 'perfil' => $perfil, 'todas_empresas' => $todas,
            'centro_custo_id' => $cc > 0 ? $cc : null, 'desconto_max_percentual' => $desconto,
            'comissao_percentual' => $comissao ?? '0.0000', 'telefone' => $tel !== '' ? $tel : null,
            '_empresas' => $empresas,
        ];
    }

    /** @param list<int> $empresas */
    private static function gravarEmpresas(int $id, array $empresas): void
    {
        sort($empresas);
        $antes = self::empresasDe($id);
        if ($antes === $empresas) {
            return;
        }
        DB::exec('DELETE FROM usuarios_empresas WHERE usuario_id = ?', [$id]);
        foreach ($empresas as $emp) {
            DB::exec('INSERT INTO usuarios_empresas (usuario_id, empresa_id) VALUES (?, ?)', [$id, $emp]);
        }
        $nomes = static fn (array $ids): array => $ids ? array_map('strval', DB::col('SELECT nome FROM empresas_unidades WHERE id IN (' . DB::in($ids) . ') ORDER BY nome', $ids)) : [];
        Audit::record('usuarios', $id, $antes ? 'EDITAR_EMPRESAS' : 'VINCULAR_EMPRESAS', ['empresas' => $nomes($antes)], ['empresas' => $nomes($empresas)]);
    }

    /** E-mail de acesso com link de "definir senha" de uso único (a senha nunca vai no e-mail). */
    private static function enviarAcesso(int $id, string $tipo): int
    {
        $u = DB::one('SELECT id, nome, email FROM usuarios WHERE id = ?', [$id]);
        if (!$u) {
            return 0;
        }
        $token = Admin\LinkSenha::gerar($id);
        $assunto = $tipo === 'novo' ? 'Seu acesso ao ' . Settings::appName() : 'Defina uma nova senha — ' . Settings::appName();
        $html = View::render('admin/usuarios/email-acesso', [
            'nome' => (string) $u['nome'], 'email' => (string) $u['email'], 'tipo' => $tipo, 'horas' => Admin\LinkSenha::VALIDADE_HORAS,
            'link' => \Erp\Core\App::url('/definir-senha/' . $token), 'login' => \Erp\Core\App::url('/login'),
            'app' => Settings::appName(), 'por' => Auth::nome(), 'subject' => $assunto,
        ]);
        return Mailer::queue((string) $u['email'], (string) $u['nome'], $assunto, $html, 'usuario_acesso');
    }

    /** @param array<string,mixed> $u */
    private static function avisar(array $u, string $assunto, string $texto): void
    {
        $html = '<p>Olá, ' . e((string) $u['nome']) . '.</p><p>' . e($texto) . '</p><p style="color:#64748b;font-size:12px">' . e(Settings::appName()) . '</p>';
        Mailer::queue((string) $u['email'], (string) $u['nome'], $assunto . ' — ' . Settings::appName(), $html, 'usuario_seguranca');
    }

    /** Senha provisória legível (sem caracteres ambíguos), aceita pela política de senha. */
    public static function senhaProvisoria(): string
    {
        $max = strlen(self::ALFABETO) - 1;
        do {
            $s = '';
            for ($i = 0; $i < 12; $i++) {
                $s .= self::ALFABETO[random_int(0, $max)];
            }
            $s = substr($s, 0, 4) . '-' . substr($s, 4, 4) . '-' . substr($s, 8, 4);
        } while (!preg_match('/\d/', $s) || !preg_match('/[a-z]/i', $s) || Auth::passwordProblem($s) !== null);
        return $s;
    }

    // ------------------------------------------------------------------ perfis

    /**
     * Cria (codigo null) ou altera um perfil. A matriz chega como lista de permissões marcadas.
     * @param array<string,mixed> $in
     */
    public static function salvarPerfil(?string $codigo, array $in, ?int $versao = null): string
    {
        $e = [];
        $atual = $codigo !== null ? self::perfil($codigo) : null;
        if ($atual) {
            self::exigirCobertura($atual);
        }
        $nome = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['nome'] ?? '')));
        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 80) {
            $e['nome'] = 'Informe o nome do perfil (3 a 80 caracteres).';
        } elseif (DB::val('SELECT 1 FROM perfis WHERE nome = ? AND codigo <> ?', [$nome, $codigo ?? ''])) {
            $e['nome'] = 'Já existe um perfil com este nome.';
        }
        $descricao = mb_substr(trim((string) ($in['descricao'] ?? '')), 0, 255);
        $perms = self::matriz((array) ($in['permissoes'] ?? []), $atual ? $atual['permissoes'] : []);
        if ($atual && $atual['codigo'] === self::PERFIL_ADMIN) {
            $perms = ['*'];
        }
        if (!$perms) {
            $e['permissoes'] = 'Marque ao menos uma permissão.';
        } elseif (!self::cobre(self::permsAtor(), $perms)) {
            $e['permissoes'] = 'Você marcou permissões que o seu perfil não tem: ' . implode(', ', self::excedentes($perms)) . '.';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        $dados = ['nome' => $nome, 'descricao' => $descricao !== '' ? $descricao : null, 'permissoes' => json_encode($perms, JSON_UNESCAPED_SLASHES)];
        return DB::tx(static function () use ($codigo, $atual, $dados, $versao, $perms): string {
            if ($atual === null) {
                $codigo = self::novoCodigo((string) $dados['nome']);
                DB::insert('perfis', $dados + ['codigo' => $codigo, 'sistema' => 0, 'criado_por' => Auth::id()]);
                Audit::record('perfis', $codigo, 'CRIAR', null, ['nome' => $dados['nome'], 'descricao' => $dados['descricao'], 'permissoes' => $perms]);
                return $codigo;
            }
            $row = DB::one('SELECT * FROM perfis WHERE codigo = ? FOR UPDATE', [$codigo]);
            if ($versao !== null && (int) $row['versao'] !== $versao) {
                throw new HttpException(409, 'Este perfil foi alterado por outra pessoa enquanto você editava. Recarregue a página e refaça a alteração.');
            }
            $antesPerms = self::decode((string) $row['permissoes']);
            DB::exec('UPDATE perfis SET nome = ?, descricao = ?, permissoes = ?, versao = versao + 1, atualizado_em = NOW(), atualizado_por = ? WHERE codigo = ?',
                [$dados['nome'], $dados['descricao'], $dados['permissoes'], Auth::id(), $codigo]);
            $antes = ['nome' => $row['nome'], 'descricao' => $row['descricao']];
            $depois = ['nome' => $dados['nome'], 'descricao' => $dados['descricao']];
            $removidas = array_values(array_diff($antesPerms, $perms));
            $incluidas = array_values(array_diff($perms, $antesPerms));
            if ($removidas || $incluidas) {
                $antes['permissoes'] = $antesPerms;
                $depois['permissoes'] = $perms;
                $depois['incluidas'] = $incluidas;
                $depois['removidas'] = $removidas;
            }
            if (Audit::diff(Audit::json($antes), Audit::json($depois))) {
                Audit::record('perfis', (string) $codigo, 'EDITAR', $antes, $depois);
            }
            self::garantirAdministrador();
            return (string) $codigo;
        });
    }

    public static function duplicarPerfil(string $codigo): string
    {
        $p = self::perfil($codigo);
        $base = 'Cópia de ' . $p['nome'];
        $nome = $base;
        for ($i = 2; DB::val('SELECT 1 FROM perfis WHERE nome = ?', [$nome]); $i++) {
            $nome = mb_substr($base, 0, 74) . ' (' . $i . ')';
        }
        return self::salvarPerfil(null, ['nome' => $nome, 'descricao' => $p['descricao'], 'permissoes' => self::expandir($p['permissoes'])]);
    }

    /** Remove um perfil personalizado que nenhum usuário (ativo ou inativo) usa. */
    public static function excluirPerfil(string $codigo, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        $p = self::perfil($codigo);
        self::exigirCobertura($p);
        if ((int) $p['sistema']) {
            throw new HttpException(409, 'Perfis padrão não podem ser removidos; ajuste as permissões ou deixe de usá-lo.');
        }
        $n = (int) DB::val('SELECT COUNT(*) FROM usuarios WHERE perfil = ?', [$codigo]);
        if ($n > 0) {
            throw new HttpException(409, sprintf('%s usa este perfil. Mude o perfil dessas pessoas antes de removê-lo.', $n === 1 ? '1 usuário' : $n . ' usuários'));
        }
        DB::tx(static function () use ($codigo, $p, $motivo): void {
            DB::exec('DELETE FROM perfis WHERE codigo = ?', [$codigo]);
            Audit::record('perfis', $codigo, 'EXCLUIR', ['nome' => $p['nome'], 'descricao' => $p['descricao'], 'permissoes' => $p['permissoes']], null, $motivo);
        });
    }

    /** @return array<string,mixed> perfil com "permissoes" decodificada */
    public static function perfil(string $codigo): array
    {
        $p = DB::one('SELECT * FROM perfis WHERE codigo = ?', [$codigo]);
        if (!$p) {
            throw new HttpException(404, 'Perfil não encontrado.');
        }
        $p['permissoes'] = self::decode((string) $p['permissoes']);
        return $p;
    }

    /**
     * Converte as caixas marcadas em lista de permissões. Mantém o curinga "modulo.*" que já existia
     * quando todas as ações do módulo continuam marcadas (assim novas ações do módulo seguem liberadas).
     * @param array<mixed> $marcadas
     * @param list<string> $anteriores
     * @return list<string>
     */
    public static function matriz(array $marcadas, array $anteriores = []): array
    {
        $sel = array_values(array_intersect(Perms::sanitize($marcadas), Perms::todas()));
        if (in_array('*', Perms::sanitize($marcadas), true)) {
            return ['*'];
        }
        if (in_array('*', $anteriores, true) && !array_diff(Perms::todas(), $sel)) {
            return ['*'];
        }
        $out = $sel;
        foreach ($anteriores as $p) {
            if (str_ends_with($p, '.*') && $p !== '*') {
                $mod = substr($p, 0, -1);
                $doModulo = array_filter(Perms::todas(), static fn (string $k): bool => str_starts_with($k, $mod));
                if ($doModulo && !array_diff($doModulo, $sel)) {
                    $out = array_values(array_diff($out, $doModulo));
                    $out[] = $p;
                }
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }

    /** @param list<string> $perms @return list<string> permissões individuais equivalentes */
    public static function expandir(array $perms): array
    {
        return in_array('*', $perms, true) ? ['*'] : array_values(array_filter(Perms::todas(), static fn (string $k): bool => Perms::grants($perms, $k)));
    }

    // ------------------------------------------------------------------ regras de escalada

    /**
     * O conjunto $ator cobre todas as permissões pedidas? "*" exige "*"; "modulo.*" exige "*" ou o mesmo curinga.
     * @param list<string> $ator @param list<string> $pedidas
     */
    public static function cobre(array $ator, array $pedidas): bool
    {
        return self::excedentes($pedidas, $ator) === [];
    }

    /**
     * Permissões pedidas que quem age não pode conceder (descrições legíveis).
     * @param list<string> $pedidas @param list<string>|null $ator
     * @return list<string>
     */
    public static function excedentes(array $pedidas, ?array $ator = null): array
    {
        $ator ??= self::permsAtor();
        if (in_array('*', $ator, true)) {
            return [];
        }
        $out = [];
        foreach ($pedidas as $p) {
            $ok = $p === '*' ? false : (str_ends_with($p, '.*') ? in_array($p, $ator, true) : Perms::grants($ator, $p));
            if (!$ok) {
                $out[] = $p === '*' ? 'acesso total' : (str_ends_with($p, '.*') ? 'todo o módulo ' . substr($p, 0, -2) : Perms::descricao($p));
            }
        }
        return $out;
    }

    /** @return list<string> */
    public static function permsAtor(): array
    {
        if (Auth::sistema()) {
            return ['*'];
        }
        return array_values(array_map('strval', (array) (Auth::user()['permissoes'] ?? [])));
    }

    /** Sempre resta ao menos um usuário ativo com acesso total. Chamado dentro da transação: a exceção desfaz a gravação. */
    private static function garantirAdministrador(): void
    {
        foreach (DB::all('SELECT p.permissoes FROM usuarios u JOIN perfis p ON p.codigo = u.perfil WHERE u.ativo = 1 FOR UPDATE') as $r) {
            if (in_array('*', self::decode((string) $r['permissoes']), true)) {
                return;
            }
        }
        throw new HttpException(409, 'Esta alteração deixaria o sistema sem nenhum administrador ativo com acesso total. Promova outra pessoa a Administrador antes.');
    }

    /** @param array<string,mixed> $p */
    private static function exigirCobertura(array $p): void
    {
        if (!self::cobre(self::permsAtor(), $p['permissoes'])) {
            throw new HttpException(403, 'Este perfil tem acessos que o seu não tem. Só um administrador com acesso igual ou maior pode alterá-lo.');
        }
    }

    private static function novoCodigo(string $nome): string
    {
        $base = strtoupper(str_replace('-', '_', \Erp\Core\Str::slug(\Erp\Core\Str::ascii($nome), 30)));
        $base = preg_match('/^[A-Z]/', $base) ? $base : 'P_' . $base;
        $base = rtrim(substr($base, 0, 34), '_') ?: 'PERFIL';
        $codigo = $base;
        for ($i = 2; DB::val('SELECT 1 FROM perfis WHERE codigo = ?', [$codigo]); $i++) {
            $codigo = $base . '_' . $i;
        }
        return $codigo;
    }

    /** @return list<string> */
    private static function decode(string $json): array
    {
        $v = json_decode($json, true);
        return is_array($v) ? array_values(array_map('strval', $v)) : [];
    }
}
