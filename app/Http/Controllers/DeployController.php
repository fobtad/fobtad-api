<?php
// app/Http/Controllers/DeployController.php
namespace App\Http\Controllers;

use Dotenv\Dotenv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * /api/deploy — run after "Update from Remote" in cPanel (there is no cPanel Terminal).
 * Reloads settings and runs database migrations. Protected by DEPLOY_KEY in .env, which is
 * read straight from the file so a newly added key works even while config is cached.
 * Only the fixed steps below can run; nothing is taken from the request except the key.
 */
class DeployController extends Controller
{
    private const STEPS = [
        ['config:clear', []],
        ['route:clear', []],
        ['view:clear', []],
        ['migrate', ['--force' => true]],
    ];

    public function form()
    {
        return response($this->page(), 200, ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
    }

    public function run(Request $request)
    {
        $expected = $this->deployKey();
        if (strlen((string) $expected) < 32) {
            return response($this->page(null, 'Deploys are switched off: set DEPLOY_KEY (at least 32 characters) in the API .env file.'), 503)
                ->header('Content-Type', 'text/html; charset=utf-8');
        }
        if (!hash_equals($expected, (string) $request->input('key'))) {
            Log::warning('Deploy page: wrong key', ['ip' => $request->ip()]);
            return response($this->page(null, 'Wrong deploy key.'), 403)->header('Content-Type', 'text/html; charset=utf-8');
        }

        $output = [];
        $ok = true;
        foreach (self::STEPS as [$command, $args]) {
            try {
                $code = Artisan::call($command, $args);
                $output[] = "$ php artisan {$command}\n" . trim(Artisan::output());
                if ($code !== 0) {
                    $ok = false;
                    break;
                }
            } catch (Throwable $e) {
                $output[] = "$ php artisan {$command}\nFAILED: " . $e->getMessage();
                $ok = false;
                break;
            }
        }

        Log::info('Deploy page run', ['ip' => $request->ip(), 'ok' => $ok]);

        return response($this->page(implode("\n\n", $output), $ok ? null : 'A step failed. Nothing after it ran. See the output.'), $ok ? 200 : 500)
            ->header('Content-Type', 'text/html; charset=utf-8');
    }

    private function deployKey(): ?string
    {
        $path = app()->environmentFilePath();
        if (!is_readable($path)) {
            return null;
        }
        try {
            return Dotenv::parse(file_get_contents($path))['DEPLOY_KEY'] ?? null;
        } catch (Throwable) {
            return null;
        }
    }

    private function page(?string $output = null, ?string $error = null): string
    {
        $out = $output !== null ? '<h2>' . ($error ? 'Stopped' : 'Done') . '</h2><pre>' . e($output) . '</pre>' : '';
        $err = $error ? '<p class="err">' . e($error) . '</p>' : '';

        return <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>FOBTAD API deploy</title>
<style>body{font-family:system-ui,sans-serif;max-width:760px;margin:40px auto;padding:0 20px;color:#042C53}
input,button{font-size:15px;padding:10px 12px;border-radius:8px;border:1px solid #c9d3dd}button{background:#042C53;color:#fff;border:none;cursor:pointer}
input{width:100%;box-sizing:border-box;margin:8px 0 12px}pre{background:#f4f6f7;padding:14px;border-radius:8px;white-space:pre-wrap;font-size:13px}
.err{color:#A32D2D;font-weight:600}p{color:#3D5A7A;line-height:1.5}</style></head><body>
<h1>FOBTAD API deploy</h1>
<p>Run this after <b>Update from Remote</b> in cPanel. It reloads settings and applies any database changes (migrations).</p>
{$err}
<form method="post" action=""><label>Deploy key<input type="password" name="key" autocomplete="current-password" required></label>
<button type="submit">Run deploy</button></form>
{$out}
</body></html>
HTML;
    }
}
