<?php

if (!function_exists('memory_graph_apply_env_file')) {
    /**
     * Parse one dotenv file and apply keys (putenv + $_ENV + $_SERVER). Returns false if missing/unreadable.
     */
    function memory_graph_apply_env_file(string $envPath): bool {
        if (!is_file($envPath) || !is_readable($envPath)) {
            return false;
        }
        $rawFile = @file_get_contents($envPath);
        if ($rawFile === false) {
            return false;
        }
        if (strncmp($rawFile, "\xEF\xBB\xBF", 3) === 0) {
            $rawFile = substr($rawFile, 3);
        }
        $lines = preg_split('/\r\n|\r|\n/', $rawFile);
        if (!is_array($lines)) {
            return true;
        }

        foreach ($lines as $line) {
            $trimmed = trim((string) $line);
            if ($trimmed === '') {
                continue;
            }
            if (strpos($trimmed, '#') === 0) {
                // Hostinger's Docker env editor can prepend "#" directly to
                // saved KEY=value rows. Treat "#KEY=value" as active, but keep
                // normal comments like "# KEY=value" or "# notes" disabled.
                if (preg_match('/^#([A-Z][A-Z0-9_]*=.*)$/', $trimmed, $m)) {
                    $trimmed = $m[1];
                } else {
                    continue;
                }
            }

            $parts = explode('=', $trimmed, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $key = trim($parts[0], " \t\n\r\0\x0B\"'");
            $value = trim($parts[1], " \t\n\r\0\x0B");
            if ($key === '') {
                continue;
            }

            if ((substr($value, 0, 1) === '"' && substr($value, -1) === '"') || (substr($value, 0, 1) === "'" && substr($value, -1) === "'")) {
                $value = substr($value, 1, -1);
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        return true;
    }
}

if (!function_exists('memory_graph_load_env')) {
    /**
     * Load env files once. Default: project .env then api/.env (later file overrides; matches vectordb Node load order).
     */
    function memory_graph_load_env(?string $path = null): void {
        static $loaded = false;
        if ($loaded) {
            return;
        }

        if ($path !== null && $path !== '') {
            memory_graph_apply_env_file($path);
            $loaded = true;

            return;
        }

        $root = __DIR__;
        $chain = [
            $root . DIRECTORY_SEPARATOR . '.env',
            $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.env',
            $root . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . '.env',
        ];
        foreach ($chain as $envPath) {
            memory_graph_apply_env_file($envPath);
        }

        $loaded = true;
    }
}

if (!function_exists('memory_graph_env_int')) {
    function memory_graph_env_int(string $key, int $default = 0): int {
        memory_graph_load_env();
        $v = memory_graph_env($key, '');
        if ($v === null || $v === '') {
            return $default;
        }
        return (int) $v;
    }
}

if (!function_exists('memory_graph_env')) {
    /**
     * Resolve env after .env is loaded. Prefer any non-empty value: empty getenv() / $_SERVER from the
     * OS or Apache must not hide a real key set in .env (PHP returns "" not false for empty vars).
     */
    function memory_graph_env(string $key, ?string $default = null): ?string {
        memory_graph_load_env();

        $candidates = [];
        if (array_key_exists($key, $_ENV)) {
            $candidates[] = (string) $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            $candidates[] = (string) $_SERVER[$key];
        }
        $g = getenv($key);
        if ($g !== false) {
            $candidates[] = (string) $g;
        }
        foreach ($candidates as $v) {
            if ($v !== '') {
                return $v;
            }
        }
        return $default;
    }
}

if (!function_exists('memory_graph_code_editor_bundled_dir')) {
    function memory_graph_code_editor_bundled_dir(): string {
        return dirname(__FILE__) . DIRECTORY_SEPARATOR . 'CodeEditor' . DIRECTORY_SEPARATOR . 'dist';
    }
}

if (!function_exists('memory_graph_code_editor_bundled_ready')) {
    function memory_graph_code_editor_bundled_ready(): bool {
        return is_file(memory_graph_code_editor_bundled_dir() . DIRECTORY_SEPARATOR . 'index.html');
    }
}

if (!function_exists('memory_graph_resolve_code_editor_url')) {
    /**
     * URL for the Monaco iframe. Prefers same-origin CodeEditor/dist (no Vite process).
     * Falls back to MEMORYGRAPH_CODE_EDITOR_URL or localhost:5174 dev server.
     */
    function memory_graph_resolve_code_editor_url(string $httpRoot = ''): string {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $root = $httpRoot;
        if ($root !== '' && $root[0] !== '/') {
            $root = '/' . $root;
        }
        if ($root !== '/' && $root !== '' && substr($root, -1) !== '/') {
            $root .= '/';
        }
        $bundledUrl = rtrim($scheme . '://' . $host . $root . 'CodeEditor/dist', '/');

        $fromEnv = trim((string) (memory_graph_env('MEMORYGRAPH_CODE_EDITOR_URL', '') ?? ''));
        $fromEnv = $fromEnv !== '' ? rtrim($fromEnv, '/') : '';

        $reqHostNorm = strtolower(preg_replace('/:\d+$/', '', explode(':', $host, 2)[0]));

        if ($fromEnv === '') {
            if (memory_graph_code_editor_bundled_ready()) {
                return $bundledUrl;
            }
            return $reqHostNorm === 'localhost' || $reqHostNorm === '127.0.0.1' || $reqHostNorm === '::1'
                ? 'http://127.0.0.1:5174'
                : $bundledUrl;
        }

        if (memory_graph_code_editor_bundled_ready()) {
            $parsed = parse_url($fromEnv);
            $envHost = strtolower((string) ($parsed['host'] ?? ''));
            $envPort = isset($parsed['port']) ? (int) $parsed['port'] : 0;
            if ($envPort === 0) {
                $envPort = (($parsed['scheme'] ?? '') === 'https') ? 443 : 80;
            }
            $envHostNorm = preg_replace('/:\d+$/', '', $envHost);
            $isViteDev = $envPort === 5174;
            $isRemoteHost = $envHostNorm !== '' && $envHostNorm !== $reqHostNorm
                && !in_array($envHostNorm, ['localhost', '127.0.0.1', '::1'], true);
            if ($isViteDev && $isRemoteHost) {
                return $bundledUrl;
            }
        }

        return $fromEnv;
    }
}
