<?php

declare(strict_types=1);

use WPP\Server\ServerRules;

return static function (): void {
    // headers_list() is always empty on the CLI, so each case runs in its own
    // process with a namespaced stand-in reporting the content type.
    $finish = static function (string $type, string $body): string {
        $script = 'namespace WPP\Frontend { function headers_list(): array { return [' . var_export('Content-Type: ' . $type, true) . ']; } }'
            . 'namespace { require ' . var_export(WPP_TEST_ROOT . '/tests/bootstrap.php', true) . ';'
            . 'if (! function_exists("is_embed")) { function is_embed(): bool { return false; } }'
            . '$s = new WPP\Settings\SettingsService(); $s->update("html", ["enabled" => true]);'
            . 'http_response_code(200);'
            . 'echo (new WPP\Frontend\PageCache($s, new WPP\Cache\CacheStore()))->finish(' . var_export($body, true) . '); }';

        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));
    };

    $robots = "User-agent: *\n" . str_repeat("Disallow: /a-long-enough-path/\n", 20);
    wpp_same($robots, $finish('text/plain; charset=utf-8', $robots), 'robots.txt passes through untouched');

    $json = (string) json_encode(['items' => array_fill(0, 40, 'a value')]);
    wpp_same($json, $finish('application/json', $json), 'JSON printed on the front end stays valid');

    $page = '<html><head></head><body>' . str_repeat('<p>text</p>', 40) . '</body></html>';
    wpp_contains('by WP Performance', $finish('text/html; charset=UTF-8', $page), 'an HTML page is still processed');

    // ---- nginx answers before PHP, so it needs every cookie the drop-in skips ----
    update_option('permalink_structure', '/%postname%/');
    $rules = (new ServerRules())->nginxRules(['enabled' => true, 'gzip' => true]);

    preg_match('/preg_match\(\'\/\^\(([^)]+)\)\//', (string) file_get_contents(WPP_TEST_ROOT . '/advanced-cache.php'), $m);
    $prefixes = array_filter(explode('|', $m[1] ?? ''));
    wpp_ok(count($prefixes) > 3, 'the drop-in cookie list was read');
    foreach ($prefixes as $prefix) {
        wpp_contains($prefix, $rules, "nginx rules skip the cache for {$prefix}");
    }

    wpp_contains('gzip_vary on;', $rules, 'nginx sends Vary: Accept-Encoding with compressed files');
};
