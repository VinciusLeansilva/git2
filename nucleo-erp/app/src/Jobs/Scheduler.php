<?php

declare(strict_types=1);

namespace Erp\Jobs;

use Erp\Core\App;
use Erp\Core\DB;
use Erp\Core\Mailer;
use Erp\Core\RateLimiter;
use Erp\Core\Settings;
use Erp\Platform\Audit;
use Erp\Platform\Notificacoes;
use Throwable;

/**
 * Tarefas periódicas. Rodam pelo cron da hospedagem (bin/cron.php, a cada 5 minutos) e, como
 * reserva, ao final de requisições web quando o cron está parado.
 *
 * Módulos registram tarefas em PROVIDERS: classes com um método estático jobs() que devolve
 * [nome => [intervalo_em_segundos, callable]].
 */
final class Scheduler
{
    /** @var list<class-string> */
    public const PROVIDERS = [
        \Erp\Domain\Alertas::class,
    ];

    /** @return array<string,array{0:int,1:callable():mixed}> */
    private static function jobs(): array
    {
        $jobs = [
            'email' => [60, static fn () => Mailer::processQueue(max(5, Settings::int('mail_batch_size', 40)))],
            'auditoria' => [86400, static fn () => self::verificarAuditoria()],
            'limpeza' => [86400, static fn () => self::limpeza()],
        ];
        foreach (self::PROVIDERS as $provider) {
            if (class_exists($provider) && method_exists($provider, 'jobs')) {
                foreach ($provider::jobs() as $name => $job) {
                    $jobs[$name] = $job;
                }
            }
        }
        return $jobs;
    }

    /** @return array<string,string> */
    public static function runDue(bool $force = false, ?string $only = null): array
    {
        if ((int) DB::val("SELECT GET_LOCK('erp_cron', 0)") !== 1) {
            return ['_lock' => 'outra execução em andamento'];
        }
        $results = [];
        try {
            DB::exec("INSERT INTO job_runs (name, last_run_at, last_status) VALUES ('_tick', NOW(), 'ok') ON DUPLICATE KEY UPDATE last_run_at = NOW()");
            $last = [];
            foreach (DB::all('SELECT name, last_run_at FROM job_runs') as $r) {
                $last[(string) $r['name']] = $r['last_run_at'] ? (int) strtotime((string) $r['last_run_at']) : 0;
            }
            foreach (self::jobs() as $name => [$interval, $fn]) {
                if ($only !== null && $only !== $name) {
                    continue;
                }
                if (!$force && isset($last[$name]) && $last[$name] + $interval - 30 > time()) {
                    continue;
                }
                try {
                    $out = \Erp\Platform\Auth::comoSistema($fn);
                    $status = 'ok' . (is_int($out) ? ' (' . $out . ')' : (is_string($out) && $out !== '' ? ' (' . $out . ')' : ''));
                } catch (Throwable $e) {
                    $status = 'erro: ' . mb_substr($e->getMessage(), 0, 200);
                    App::logException($e, ['job' => $name]);
                }
                DB::exec(
                    'INSERT INTO job_runs (name, last_run_at, last_status) VALUES (?, NOW(), ?) ON DUPLICATE KEY UPDATE last_run_at = NOW(), last_status = VALUES(last_status)',
                    [$name, mb_substr($status, 0, 255)]
                );
                $results[$name] = $status;
            }
        } finally {
            DB::val("SELECT RELEASE_LOCK('erp_cron')");
        }
        return $results;
    }

    /** Reserva: roda as tarefas se o cron estiver parado há mais de 10 minutos. */
    public static function maybeRunLazy(): void
    {
        $tick = DB::val("SELECT last_run_at FROM job_runs WHERE name = '_tick'");
        if ($tick && strtotime((string) $tick) > time() - 600) {
            return;
        }
        self::runDue();
    }

    private static function verificarAuditoria(): string
    {
        $r = Audit::verify();
        if (!$r['ok']) {
            Notificacoes::paraPermissao(
                'admin.auditoria',
                'seguranca',
                'Trilha de auditoria com inconsistência',
                'A verificação encontrou um problema no registro #' . $r['primeiro_erro'] . ': ' . $r['detalhe'],
                '/admin/auditoria/verificar',
                'audit-broken-' . $r['primeiro_erro']
            );
            return 'inconsistente em #' . $r['primeiro_erro'];
        }
        return $r['verificados'] . ' registros íntegros';
    }

    private static function limpeza(): int
    {
        $n = RateLimiter::cleanup();
        $n += DB::exec("DELETE FROM email_queue WHERE status = 'sent' AND sent_at < NOW() - INTERVAL 90 DAY");
        $n += Notificacoes::limpar();
        $dir = App::storagePath('logs/mail');
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.html') ?: [] as $f) {
                if (filemtime($f) < time() - 86400 * 14) {
                    @unlink($f);
                }
            }
        }
        $tmp = App::storagePath('cache');
        foreach (glob($tmp . '/tmp_*') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
        return $n;
    }
}
