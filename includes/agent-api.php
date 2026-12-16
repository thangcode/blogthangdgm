<?php
/**
 * includes/agent-api.php
 * Tầng lõi cho Cổng Agent API:
 *  - Quản lý schema bảng agent_api_keys, agent_api_logs, agent_api_rate (idempotent)
 *  - Xác thực API Key (hỗ trợ X-API-Key và Authorization: Bearer), phân quyền scopes, whitelist IP
 *  - Rate-limit theo Key/IP + chống brute-force dò Key
 *  - Ghi nhật ký gọi API (ẩn khóa bí mật & rút gọn payload lớn)
 *  - Chuẩn hóa nội dung bài viết (Markdown -> HTML, lọc XSS giữ định dạng blog + YouTube)
 *  - Lưu ảnh vào Media Library từ Multipart File, Base64 hoặc Remote URL (chống SSRF, re-encode GD, nén WebP)
 */

if (!function_exists('agent_api_ensure_schema')) {
    function agent_api_ensure_schema(PDO $pdo): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `agent_api_keys` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(120) NOT NULL,
                `key_prefix` VARCHAR(24) NOT NULL,
                `key_hash` CHAR(64) NOT NULL,
                `scopes` VARCHAR(255) NOT NULL DEFAULT 'read,media,post:create,post:update,ai',
                `force_draft` TINYINT(1) NOT NULL DEFAULT 0,
                `default_author` VARCHAR(150) NOT NULL DEFAULT '',
                `allowed_ips` TEXT NULL,
                `status` TINYINT(1) NOT NULL DEFAULT 1,
                `last_used_at` DATETIME NULL DEFAULT NULL,
                `last_used_ip` VARCHAR(45) NULL DEFAULT NULL,
                `requests_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `created_by` INT NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_aak_hash` (`key_hash`),
                KEY `idx_aak_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('agent_api_ensure_schema keys error: ' . $e->getMessage());
        }

        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `agent_api_logs` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `key_id` INT UNSIGNED NULL DEFAULT NULL,
                `key_name` VARCHAR(120) NOT NULL DEFAULT '',
                `action` VARCHAR(64) NOT NULL DEFAULT '',
                `method` VARCHAR(10) NOT NULL DEFAULT '',
                `endpoint` VARCHAR(255) NOT NULL DEFAULT '',
                `http_status` SMALLINT UNSIGNED NOT NULL DEFAULT 200,
                `resource_type` VARCHAR(40) NULL DEFAULT NULL,
                `resource_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
                `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
                `request_summary` TEXT NULL,
                `response_message` VARCHAR(500) NOT NULL DEFAULT '',
                `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_aal_created` (`created_at`),
                KEY `idx_aal_key` (`key_id`),
                KEY `idx_aal_action` (`action`),
                KEY `idx_aal_status` (`http_status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('agent_api_ensure_schema logs error: ' . $e->getMessage());
        }

        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `agent_api_rate` (
                `bucket_key` VARCHAR(96) NOT NULL,
                `bucket` BIGINT UNSIGNED NOT NULL,
                `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`bucket_key`, `bucket`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('agent_api_ensure_schema rate error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('agent_api_all_scopes')) {
    /** Danh sách toàn bộ quyền hạn hỗ trợ cho từng API Key. */
    function agent_api_all_scopes(): array
    {
        return [
            'read'        => 'Đọc danh mục, tags & bài viết',
            'media'       => 'Upload ảnh lên Media Library',
            'post:create' => 'Tạo bài viết mới',
            'post:update' => 'Cập nhật bài viết đã có',
            'ai'          => 'Dùng AI của web (tạo ảnh / hàng đợi viết bài)',
        ];
    }
}

if (!function_exists('agent_api_normalize_scopes')) {
    /** Chuẩn hóa danh sách quyền về chuỗi CSV hợp lệ. */
    function agent_api_normalize_scopes($input): string
    {
        $valid = array_keys(agent_api_all_scopes());
        $raw = is_array($input) ? $input : explode(',', (string) $input);
        $picked = [];
        foreach ($raw as $item) {
            $s = strtolower(trim((string) $item));
            if (in_array($s, $valid, true) && !in_array($s, $picked, true)) {
                $picked[] = $s;
            }
        }
        return implode(',', $picked);
    }
}

if (!function_exists('agent_api_key_scopes_list')) {
    function agent_api_key_scopes_list(array $keyRow): array
    {
        $csv = agent_api_normalize_scopes((string) ($keyRow['scopes'] ?? ''));
        return $csv === '' ? [] : explode(',', $csv);
    }
}

if (!function_exists('agent_api_key_has_scope')) {
    function agent_api_key_has_scope(array $keyRow, string $scope): bool
    {
        return in_array($scope, agent_api_key_scopes_list($keyRow), true);
    }
}

if (!function_exists('agent_api_generate_raw_key')) {
    /** Sinh API Key ngẫu nhiên an toàn: chỉ trả full key 1 lần, DB chỉ lưu SHA-256. */
    function agent_api_generate_raw_key(): array
    {
        $raw = 'agk_' . bin2hex(random_bytes(24));
        return [
            'raw'    => $raw,
            'prefix' => substr($raw, 0, 12),
            'hash'   => hash('sha256', $raw),
        ];
    }
}

if (!function_exists('agent_api_upsert_setting')) {
    function agent_api_upsert_setting(PDO $pdo, string $key, string $value): void
    {
        $stmt = $pdo->prepare('SELECT id FROM settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        if ($stmt->fetchColumn()) {
            $pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$value, $key]);
            return;
        }
        $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group) VALUES (?, ?, 'agent_api')")
            ->execute([$key, $value]);
    }
}

if (!function_exists('agent_api_settings')) {
    /** Đọc cấu hình cổng Agent API kèm giá trị mặc định an toàn. */
    function agent_api_settings(): array
    {
        $enabled = (string) get_setting('agent_api_enabled', '1');
        $policy = (string) get_setting('agent_api_post_policy', 'allow_agent');
        if (!in_array($policy, ['allow_agent', 'force_draft'], true)) {
            $policy = 'allow_agent';
        }
        $rateLimit = (int) get_setting('agent_api_rate_limit', '60');
        $rateLimit = max(5, min(600, $rateLimit > 0 ? $rateLimit : 60));
        $defaultAuthor = trim((string) get_setting('agent_api_default_author', 'AI Agent'));
        if ($defaultAuthor === '') {
            $defaultAuthor = 'AI Agent';
        }

        return [
            'enabled'        => in_array(strtolower(trim($enabled)), ['1', 'true', 'yes', 'on'], true),
            'post_policy'    => $policy,
            'rate_limit'     => $rateLimit,
            'default_author' => $defaultAuthor,
        ];
    }
}

if (!function_exists('agent_api_extract_token')) {
    /**
     * Trích xuất API Key từ request header.
     * Hỗ trợ đồng thời:
     *   - X-API-Key: agk_...
     *   - Authorization: Bearer agk_...
     */
    function agent_api_extract_token(): string
    {
        $candidates = [];
        if (!empty($_SERVER['HTTP_X_API_KEY'])) {
            $candidates[] = (string) $_SERVER['HTTP_X_API_KEY'];
        }
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $srvKey) {
            if (!empty($_SERVER[$srvKey])) {
                $candidates[] = (string) $_SERVER[$srvKey];
            }
        }
        if (function_exists('getallheaders')) {
            $headers = @getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    $lk = strtolower((string) $k);
                    if ($lk === 'x-api-key' || $lk === 'authorization') {
                        $candidates[] = (string) $v;
                    }
                }
            }
        } elseif (function_exists('apache_request_headers')) {
            $headers = @apache_request_headers();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    $lk = strtolower((string) $k);
                    if ($lk === 'x-api-key' || $lk === 'authorization') {
                        $candidates[] = (string) $v;
                    }
                }
            }
        }

        foreach ($candidates as $raw) {
            $raw = trim($raw);
            if ($raw === '') {
                continue;
            }
            if (preg_match('/^Bearer\s+([A-Za-z0-9._\-]+)$/i', $raw, $m)) {
                return trim($m[1]);
            }
            if (strpos($raw, ' ') === false) {
                return $raw;
            }
        }
        return '';
    }
}

if (!function_exists('agent_api_rate_hit')) {
    function agent_api_rate_hit(PDO $pdo, string $bucketKey, int $windowSeconds, bool $increment = true): int
    {
        $windowSeconds = max(1, $windowSeconds);
        $bucket = intdiv(time(), $windowSeconds);
        $bucketKey = substr($bucketKey, 0, 96);
        try {
            if ($increment) {
                $pdo->prepare(
                    "INSERT INTO `agent_api_rate` (bucket_key, bucket, hits) VALUES (?, ?, 1)
                     ON DUPLICATE KEY UPDATE hits = hits + 1"
                )->execute([$bucketKey, $bucket]);
            }
            $st = $pdo->prepare("SELECT hits FROM `agent_api_rate` WHERE bucket_key = ? AND bucket = ?");
            $st->execute([$bucketKey, $bucket]);
            $hits = (int) $st->fetchColumn();

            if ($increment && mt_rand(1, 50) === 1) {
                $pdo->prepare("DELETE FROM `agent_api_rate` WHERE bucket < ?")->execute([$bucket - 10]);
            }
            return $hits;
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('agent_api_ip_allowed')) {
    function agent_api_ip_allowed(string $ip, string $allowList): bool
    {
        $allowList = trim($allowList);
        if ($allowList === '') {
            return true;
        }
        if ($ip === '') {
            return false;
        }
        $entries = preg_split('/[\r\n,]+/', $allowList) ?: [];
        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (function_exists('ip_in_cidr')) {
                if (ip_in_cidr($ip, $entry)) {
                    return true;
                }
            } elseif ($ip === $entry) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('agent_api_authenticate')) {
    /**
     * Xác thực request gọi tới cổng Agent API.
     * @return array{ok:bool, http?:int, code?:string, message?:string, key?:array, ip:string, settings:array, rate_headers?:array}
     */
    function agent_api_authenticate(PDO $pdo): array
    {
        agent_api_ensure_schema($pdo);
        $settings = agent_api_settings();
        $ip = function_exists('get_trusted_client_ip')
            ? get_trusted_client_ip()
            : (function_exists('get_client_ip_address') ? get_client_ip_address() : (string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        if (!$settings['enabled']) {
            return [
                'ok'       => false,
                'http'     => 503,
                'code'     => 'api_disabled',
                'message'  => 'Cổng Agent API hiện đang tắt trên website.',
                'ip'       => $ip,
                'settings' => $settings,
            ];
        }

        // Chống dò API Key: tối đa 15 lần sai / 5 phút trên mỗi IP.
        $failBucket = 'auth_fail:' . ($ip !== '' ? $ip : 'unknown');
        $recentFails = agent_api_rate_hit($pdo, $failBucket, 300, false);
        if ($recentFails >= 15) {
            return [
                'ok'       => false,
                'http'     => 429,
                'code'     => 'auth_rate_limited',
                'message'  => 'Quá nhiều lần xác thực thất bại. Vui lòng thử lại sau 5 phút.',
                'ip'       => $ip,
                'settings' => $settings,
            ];
        }

        $token = agent_api_extract_token();
        if ($token === '') {
            return [
                'ok'       => false,
                'http'     => 401,
                'code'     => 'missing_api_key',
                'message'  => 'Thiếu API Key. Hãy gửi qua header X-API-Key hoặc Authorization: Bearer <key>.',
                'ip'       => $ip,
                'settings' => $settings,
            ];
        }

        $hash = hash('sha256', $token);
        $keyRow = null;
        try {
            $st = $pdo->prepare("SELECT * FROM `agent_api_keys` WHERE key_hash = ? LIMIT 1");
            $st->execute([$hash]);
            $keyRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $keyRow = null;
        }

        if (!$keyRow) {
            agent_api_rate_hit($pdo, $failBucket, 300, true);
            return [
                'ok'       => false,
                'http'     => 401,
                'code'     => 'invalid_api_key',
                'message'  => 'API Key không hợp lệ hoặc đã bị thu hồi.',
                'ip'       => $ip,
                'settings' => $settings,
            ];
        }

        if ((int) ($keyRow['status'] ?? 0) !== 1) {
            return [
                'ok'       => false,
                'http'     => 403,
                'code'     => 'key_disabled',
                'message'  => 'API Key này đang bị tạm khóa.',
                'key'      => $keyRow,
                'ip'       => $ip,
                'settings' => $settings,
            ];
        }

        if (!agent_api_ip_allowed($ip, (string) ($keyRow['allowed_ips'] ?? ''))) {
            return [
                'ok'       => false,
                'http'     => 403,
                'code'     => 'ip_not_allowed',
                'message'  => 'Địa chỉ IP hiện tại không nằm trong danh sách cho phép của API Key này.',
                'key'      => $keyRow,
                'ip'       => $ip,
                'settings' => $settings,
            ];
        }

        $limit = (int) $settings['rate_limit'];
        $hits = agent_api_rate_hit($pdo, 'key:' . (int) $keyRow['id'], 60, true);
        $rateHeaders = [
            'X-RateLimit-Limit'     => (string) $limit,
            'X-RateLimit-Remaining' => (string) max(0, $limit - $hits),
        ];
        if ($hits > $limit) {
            return [
                'ok'           => false,
                'http'         => 429,
                'code'         => 'rate_limited',
                'message'      => 'Vượt quá giới hạn ' . $limit . ' yêu cầu/phút. Vui lòng chờ giây lát.',
                'key'          => $keyRow,
                'ip'           => $ip,
                'settings'     => $settings,
                'rate_headers' => $rateHeaders,
            ];
        }

        try {
            $pdo->prepare("UPDATE `agent_api_keys` SET last_used_at = NOW(), last_used_ip = ?, requests_count = requests_count + 1 WHERE id = ?")
                ->execute([$ip, (int) $keyRow['id']]);
        } catch (Throwable $e) {
        }

        return [
            'ok'           => true,
            'key'          => $keyRow,
            'ip'           => $ip,
            'settings'     => $settings,
            'rate_headers' => $rateHeaders,
        ];
    }
}

if (!function_exists('agent_api_summarize_payload')) {
    /** Rút gọn và che dữ liệu nhạy cảm trước khi lưu vào bảng agent_api_logs. */
    function agent_api_summarize_payload(array $data, int $depth = 0): array
    {
        $secretKeys = ['api_key', 'x_api_key', 'key', 'token', 'secret', 'password', 'authorization'];
        $blobKeys = ['image_base64', 'thumbnail_base64', 'base64', 'file_data'];
        $out = [];
        $count = 0;
        foreach ($data as $k => $v) {
            if ($count >= 25) {
                $out['__truncated'] = true;
                break;
            }
            $count++;
            $lk = strtolower((string) $k);
            if (in_array($lk, $secretKeys, true)) {
                $out[$k] = '[REDACTED]';
                continue;
            }
            if (in_array($lk, $blobKeys, true)) {
                $out[$k] = '[BASE64 len=' . strlen((string) $v) . ']';
                continue;
            }
            if (is_array($v)) {
                $out[$k] = $depth < 2 ? agent_api_summarize_payload($v, $depth + 1) : '[array(' . count($v) . ')]';
                continue;
            }
            if (is_bool($v) || is_int($v) || is_float($v) || $v === null) {
                $out[$k] = $v;
                continue;
            }
            $str = (string) $v;
            if ($lk === 'content') {
                $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags($str)));
                $out[$k] = '[len=' . mb_strlen($str, 'UTF-8') . '] ' . mb_substr($plain, 0, 120, 'UTF-8');
            } elseif (mb_strlen($str, 'UTF-8') > 200) {
                $out[$k] = mb_substr($str, 0, 200, 'UTF-8') . '…';
            } else {
                $out[$k] = $str;
            }
        }
        return $out;
    }
}

if (!function_exists('agent_api_log')) {
    /** Ghi 1 dòng nhật ký vào bảng agent_api_logs (best-effort, không làm lỗi API). */
    function agent_api_log(PDO $pdo, array $entry): void
    {
        try {
            agent_api_ensure_schema($pdo);
            $summary = null;
            if (isset($entry['request_data']) && is_array($entry['request_data']) && !empty($entry['request_data'])) {
                $clean = agent_api_summarize_payload($entry['request_data']);
                $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($json)) {
                    $summary = mb_substr($json, 0, 3000, 'UTF-8');
                }
            } elseif (!empty($entry['request_summary'])) {
                $summary = mb_substr((string) $entry['request_summary'], 0, 3000, 'UTF-8');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO `agent_api_logs`
                    (key_id, key_name, action, method, endpoint, http_status, resource_type, resource_id, ip_address, user_agent, request_summary, response_message, duration_ms, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
            );
            $stmt->execute([
                !empty($entry['key_id']) ? (int) $entry['key_id'] : null,
                mb_substr((string) ($entry['key_name'] ?? ''), 0, 120, 'UTF-8'),
                mb_substr((string) ($entry['action'] ?? ''), 0, 64, 'UTF-8'),
                mb_substr(strtoupper((string) ($entry['method'] ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET'))), 0, 10, 'UTF-8'),
                mb_substr((string) ($entry['endpoint'] ?? ($_SERVER['REQUEST_URI'] ?? '/api/agent.php')), 0, 255, 'UTF-8'),
                max(100, min(599, (int) ($entry['http_status'] ?? 200))),
                !empty($entry['resource_type']) ? mb_substr((string) $entry['resource_type'], 0, 40, 'UTF-8') : null,
                !empty($entry['resource_id']) ? (int) $entry['resource_id'] : null,
                mb_substr((string) ($entry['ip_address'] ?? ''), 0, 45, 'UTF-8'),
                mb_substr((string) ($entry['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255, 'UTF-8'),
                $summary,
                mb_substr((string) ($entry['response_message'] ?? ''), 0, 500, 'UTF-8'),
                max(0, (int) ($entry['duration_ms'] ?? 0)),
            ]);

            // Dọn tự động rất thưa (log quá 90 ngày) để bảng không phình vô hạn.
            if (mt_rand(1, 200) === 1) {
                $pdo->exec("DELETE FROM `agent_api_logs` WHERE created_at < (NOW() - INTERVAL 90 DAY)");
            }
        } catch (Throwable $e) {
            error_log('agent_api_log failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('agent_api_resolve_owner_id')) {
    /** Tìm user_id admin hợp lệ cho các tác vụ cần owner_id (như ai_jobs / media_library). */
    function agent_api_resolve_owner_id(PDO $pdo, array $keyRow): int
    {
        $createdBy = (int) ($keyRow['created_by'] ?? 0);
        try {
            if ($createdBy > 0) {
                $st = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' LIMIT 1");
                $st->execute([$createdBy]);
                $uid = (int) $st->fetchColumn();
                if ($uid > 0) {
                    return $uid;
                }
            }
            $uid = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn();
            return $uid > 0 ? $uid : 1;
        } catch (Throwable $e) {
            return $createdBy > 0 ? $createdBy : 1;
        }
    }
}

/* ============================================================================
 * CHUYỂN ĐỔI MARKDOWN -> HTML & LỌC AN TOÀN HTML BÀI VIẾT
 * ========================================================================== */

if (!function_exists('agent_api_inline_markdown')) {
    function agent_api_inline_markdown(string $text): string
    {
        // Tách inline code trước để không format nhầm bên trong `code`.
        $codeTokens = [];
        $text = preg_replace_callback('/`([^`\n]+)`/', static function ($m) use (&$codeTokens) {
            $idx = count($codeTokens);
            $codeTokens[$idx] = '<code>' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</code>';
            return "\x1ACODE{$idx}\x1A";
        }, $text);

        // Chỉ escape dấu '<' đứng lẻ (vd: "a < b", "<= 65"), giữ thẻ HTML nội tuyến để bộ lọc XSS phía sau xử lý đồng nhất.
        $text = preg_replace('/<(?![a-zA-Z\/!])/', '&lt;', (string) $text);

        // Ảnh: ![alt](url)
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)/', static function ($m) {
            $alt = htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8');
            $url = trim($m[2]);
            if (preg_match('/^(?:javascript|vbscript|data):/i', $url)) {
                return '';
            }
            $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
            return '<figure style="margin:1.5rem 0;text-align:center"><img src="' . $safeUrl . '" alt="' . $alt . '" loading="lazy" style="max-width:100%;height:auto;border-radius:8px"></figure>';
        }, (string) $text);

        // Link: [label](url)
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function ($m) {
            $label = htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8');
            $url = trim($m[2]);
            if (preg_match('/^(?:javascript|vbscript|data):/i', $url)) {
                return $label;
            }
            $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
            return '<a href="' . $safeUrl . '">' . $label . '</a>';
        }, (string) $text);

        // Bold + Italic
        $text = preg_replace('/\*\*\*(.+?)\*\*\*/u', '<strong><em>$1</em></strong>', (string) $text);
        $text = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', (string) $text);
        $text = preg_replace('/__(.+?)__/u', '<strong>$1</strong>', (string) $text);
        $text = preg_replace('/(?<!\*)\*(?!\s)(.+?)(?<!\s)\*(?!\*)/u', '<em>$1</em>', (string) $text);

        foreach ($codeTokens as $idx => $htmlCode) {
            $text = str_replace("\x1ACODE{$idx}\x1A", $htmlCode, (string) $text);
        }
        return (string) $text;
    }
}

if (!function_exists('agent_api_markdown_to_html')) {
    /** Chuyển Markdown phổ biến (heading, list, table, code fence, quote, ảnh, link) sang HTML sạch. */
    function agent_api_markdown_to_html(string $md): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", trim($md));
        if ($md === '') {
            return '';
        }

        // Tách fenced code blocks ```lang ... ```
        $fences = [];
        $md = preg_replace_callback('/^```([a-zA-Z0-9_+-]*)\n(.*?)^```/ms', static function ($m) use (&$fences) {
            $idx = count($fences);
            $lang = trim($m[1]);
            $cls = $lang !== '' ? ' class="language-' . htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') . '"' : '';
            $fences[$idx] = '<pre><code' . $cls . '>' . htmlspecialchars(rtrim($m[2], "\n"), ENT_QUOTES, 'UTF-8') . '</code></pre>';
            return "\n\x1AFENCE{$idx}\x1A\n";
        }, $md);

        $lines = explode("\n", (string) $md);
        $html = [];
        $n = count($lines);
        $i = 0;

        while ($i < $n) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if ($trimmed === '') {
                $i++;
                continue;
            }

            if (preg_match('/^\x1AFENCE(\d+)\x1A$/', $trimmed, $fm)) {
                $html[] = $fences[(int) $fm[1]] ?? '';
                $i++;
                continue;
            }

            // Horizontal rule
            if (preg_match('/^(?:---|\*\*\*|___)\s*$/', $trimmed)) {
                $html[] = '<hr>';
                $i++;
                continue;
            }

            // Headings (# -> h2 để chuẩn SEO 1 H1 cho trang bài viết)
            if (preg_match('/^(#{1,6})\s+(.+)$/u', $trimmed, $hm)) {
                $level = strlen($hm[1]);
                if ($level === 1) {
                    $level = 2;
                }
                $content = preg_replace('/\s+#+\s*$/', '', $hm[2]);
                $html[] = "<h{$level}>" . agent_api_inline_markdown((string) $content) . "</h{$level}>";
                $i++;
                continue;
            }

            // Markdown Table
            if (strpos($trimmed, '|') !== false && ($i + 1) < $n && preg_match('/^\s*\|?(?:\s*:?-{3,}:?\s*\|)+\s*:?-{3,}:?\s*\|?\s*$/', $lines[$i + 1])) {
                $parseCells = static function (string $row): array {
                    $row = trim($row);
                    $row = trim($row, '|');
                    return array_map('trim', explode('|', $row));
                };
                $headers = $parseCells($trimmed);
                $i += 2; // bỏ qua dòng phân cách
                $t = '<table class="table table-bordered"><thead><tr>';
                foreach ($headers as $h) {
                    $t .= '<th>' . agent_api_inline_markdown($h) . '</th>';
                }
                $t .= '</tr></thead><tbody>';
                while ($i < $n && strpos(trim($lines[$i]), '|') !== false && trim($lines[$i]) !== '') {
                    $cells = $parseCells($lines[$i]);
                    $t .= '<tr>';
                    foreach ($headers as $ci => $_) {
                        $t .= '<td>' . agent_api_inline_markdown($cells[$ci] ?? '') . '</td>';
                    }
                    $t .= '</tr>';
                    $i++;
                }
                $t .= '</tbody></table>';
                $html[] = $t;
                continue;
            }

            // Blockquote
            if (preg_match('/^>\s?(.*)$/u', $trimmed)) {
                $qLines = [];
                while ($i < $n && preg_match('/^\s*>\s?(.*)$/u', $lines[$i], $qm)) {
                    $qLines[] = agent_api_inline_markdown($qm[1]);
                    $i++;
                }
                $html[] = '<blockquote><p>' . implode('<br>', $qLines) . '</p></blockquote>';
                continue;
            }

            // Unordered list
            if (preg_match('/^[-*+]\s+(.+)$/u', $trimmed)) {
                $ul = '<ul>';
                while ($i < $n && preg_match('/^\s*[-*+]\s+(.+)$/u', $lines[$i], $lm)) {
                    $ul .= '<li>' . agent_api_inline_markdown($lm[1]) . '</li>';
                    $i++;
                }
                $ul .= '</ul>';
                $html[] = $ul;
                continue;
            }

            // Ordered list
            if (preg_match('/^\d+[.)]\s+(.+)$/u', $trimmed)) {
                $ol = '<ol>';
                while ($i < $n && preg_match('/^\s*\d+[.)]\s+(.+)$/u', $lines[$i], $lm)) {
                    $ol .= '<li>' . agent_api_inline_markdown($lm[1]) . '</li>';
                    $i++;
                }
                $ol .= '</ol>';
                $html[] = $ol;
                continue;
            }

            // Nếu dòng vốn là block HTML thô nhúng trong Markdown
            if (preg_match('/^<(?:div|figure|table|iframe|p|h[1-6]|ul|ol|blockquote|pre|section)\b/i', $trimmed)) {
                $html[] = $line;
                $i++;
                continue;
            }

            // Paragraph
            $pLines = [];
            while ($i < $n) {
                $cur = trim($lines[$i]);
                if (
                    $cur === ''
                    || preg_match('/^(?:#{1,6}\s|[-*+]\s|\d+[.)]\s|>\s?|---|\*\*\*|___|\x1AFENCE\d+\x1A)/u', $cur)
                    || (strpos($cur, '|') !== false && ($i + 1) < $n && preg_match('/^\s*\|?(?:\s*:?-{3,}:?\s*\|)+/', $lines[$i + 1]))
                ) {
                    break;
                }
                $pLines[] = agent_api_inline_markdown($cur);
                $i++;
            }
            if (!empty($pLines)) {
                $html[] = '<p>' . implode(' ', $pLines) . '</p>';
            }
        }

        return implode("\n", $html);
    }
}

if (!function_exists('agent_api_looks_like_html')) {
    function agent_api_looks_like_html(string $content): bool
    {
        return preg_match('/<(?:p|h[1-6]|div|ul|ol|li|table|figure|blockquote|article|section|br)\b[^>]*>/i', $content) === 1;
    }
}

if (!function_exists('agent_api_sanitize_post_html')) {
    /**
     * Lọc XSS trên nội dung HTML do Agent gửi lên nhưng giữ trọn định dạng bài viết
     * (heading, bảng, ảnh, danh sách, code block, blockquote và iframe YouTube).
     */
    function agent_api_sanitize_post_html(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        // Loại bỏ hoàn toàn các thẻ nguy hiểm kèm nội dung bên trong.
        $html = preg_replace('#<(script|style|object|embed|applet|form|svg|math|meta|link|base|frame|frameset)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<(?:script|style|object|embed|applet|form|svg|math|input|button|textarea|select|meta|link|base)\b[^>]*/?>#is', '', (string) $html);

        // Chỉ giữ <iframe> nếu src là YouTube embed hợp lệ.
        $html = preg_replace_callback('#<iframe\b[^>]*>.*?</iframe>#is', static function ($m) {
            if (preg_match('/\bsrc\s*=\s*(["\'])([^"\']+)\1/i', $m[0], $sm)) {
                $src = trim($sm[2]);
                if (function_exists('blog_youtube_id')) {
                    $ytId = blog_youtube_id($src);
                    if ($ytId && function_exists('blog_youtube_iframe')) {
                        return blog_youtube_iframe($ytId);
                    }
                }
                if (preg_match('#^https://(?:www\.)?youtube(?:-nocookie)?\.com/embed/[A-Za-z0-9_-]{11}#i', $src)) {
                    return $m[0];
                }
            }
            return '';
        }, (string) $html);

        // Gỡ bỏ mọi inline event handler on*=...
        $html = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', (string) $html);

        // Chặn javascript: / vbscript: / data:text/html trong href/src (cả có ngoặc lẫn không ngoặc).
        $html = preg_replace_callback('/\b(href|src|action|formaction|poster)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>`]+))/is', static function ($m) {
            $attr = $m[1];
            $rawVal = $m[2] ?? ($m[3] ?? ($m[4] ?? ''));
            $val = trim(html_entity_decode((string) $rawVal, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $norm = preg_replace('/[\x00-\x20]+/', '', $val);
            if (preg_match('/^(?:javascript|vbscript):/i', (string) $norm)) {
                return $attr . '="#"';
            }
            if (strncasecmp((string) $norm, 'data:', 5) === 0 && !preg_match('#^data:image/(?:png|jpe?g|gif|webp);base64,#i', (string) $norm)) {
                return $attr . '="#"';
            }
            return $m[0];
        }, (string) $html);

        if (function_exists('blog_demote_headings')) {
            $html = blog_demote_headings((string) $html);
        }

        return trim((string) $html);
    }
}

if (!function_exists('agent_api_prepare_content')) {
    /** Chuẩn hóa nội dung (auto/html/markdown) sang HTML an toàn sẵn sàng lưu vào posts.content. */
    function agent_api_prepare_content(string $rawContent, string $format = 'auto'): string
    {
        $format = strtolower(trim($format));
        if ($format === 'markdown' || $format === 'md') {
            $html = agent_api_markdown_to_html($rawContent);
        } elseif ($format === 'html') {
            $html = $rawContent;
        } else {
            $html = agent_api_looks_like_html($rawContent)
                ? $rawContent
                : agent_api_markdown_to_html($rawContent);
        }
        return agent_api_sanitize_post_html($html);
    }
}

/* ============================================================================
 * LƯU TRỮ ẢNH AN TOÀN (CHỐNG SSRF, RE-ENCODE GD, NÉN WEBP, MEDIA LIBRARY)
 * ========================================================================== */

if (!function_exists('agent_api_is_public_ip')) {
    function agent_api_is_public_ip(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}

if (!function_exists('agent_api_validate_remote_url')) {
    /**
     * Kiểm tra URL từ xa chống SSRF: chỉ http/https port 80/443 và mọi IP phân giải phải là Public IP.
     * @return array{ok:bool, ip?:string, host?:string, port?:int, error?:string}
     */
    function agent_api_validate_remote_url(string $url): array
    {
        $parts = @parse_url(trim($url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return ['ok' => false, 'error' => 'URL ảnh không hợp lệ.'];
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'error' => 'Chỉ hỗ trợ URL ảnh http hoặc https.'];
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443], true)) {
            return ['ok' => false, 'error' => 'Chỉ cho phép tải ảnh qua cổng chuẩn 80/443.'];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => 'URL ảnh không được chứa thông tin đăng nhập.'];
        }

        $host = trim((string) $parts['host'], '[]');
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = array_merge($ips, $v4);
            }
            if (function_exists('dns_get_record') && defined('DNS_AAAA')) {
                $aaaa = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaa)) {
                    foreach ($aaaa as $rec) {
                        if (!empty($rec['ipv6'])) {
                            $ips[] = $rec['ipv6'];
                        }
                    }
                }
            }
        }

        $ips = array_values(array_unique(array_filter($ips)));
        if (empty($ips)) {
            return ['ok' => false, 'error' => 'Không phân giải được tên miền của URL ảnh.'];
        }
        foreach ($ips as $ip) {
            if (!agent_api_is_public_ip($ip)) {
                return ['ok' => false, 'error' => 'URL ảnh trỏ tới địa chỉ nội bộ bị chặn (SSRF protection).'];
            }
        }

        return ['ok' => true, 'ip' => $ips[0], 'host' => $host, 'port' => $port];
    }
}

if (!function_exists('agent_api_fetch_remote_image_bytes')) {
    /** Tải bytes ảnh từ URL công khai, kiểm tra SSRF ở từng bước redirect (tối đa 3 hop, <= 8MB). */
    function agent_api_fetch_remote_image_bytes(string $url, ?string &$error = null): ?string
    {
        if (!function_exists('curl_init')) {
            $error = 'Máy chủ chưa bật cURL để tải ảnh từ URL.';
            return null;
        }

        $maxBytes = 8 * 1024 * 1024;
        $currentUrl = trim($url);

        for ($hop = 0; $hop <= 3; $hop++) {
            $check = agent_api_validate_remote_url($currentUrl);
            if (!$check['ok']) {
                $error = $check['error'] ?? 'URL ảnh không hợp lệ.';
                return null;
            }

            $ch = curl_init($currentUrl);
            if ($ch === false) {
                $error = 'Không khởi tạo được kết nối tải ảnh.';
                return null;
            }

            $body = '';
            $tooLarge = false;
            $redirectLocation = '';

            $ssl = function_exists('app_curl_ssl_opts')
                ? app_curl_ssl_opts()
                : [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];

            curl_setopt_array($ch, $ssl);
            $opts = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_NOSIGNAL       => true,
                CURLOPT_USERAGENT      => 'BlogAgentMediaFetcher/1.0',
                CURLOPT_HEADERFUNCTION => static function ($handle, string $headerLine) use (&$redirectLocation): int {
                    if (stripos($headerLine, 'Location:') === 0) {
                        $redirectLocation = trim(substr($headerLine, 9));
                    }
                    return strlen($headerLine);
                },
                CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                    if (strlen($body) + strlen($chunk) > $maxBytes) {
                        $tooLarge = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS')) {
                $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if (defined('CURLOPT_RESOLVE') && !filter_var($check['host'], FILTER_VALIDATE_IP)) {
                // Ghim IP đã kiểm tra để chống DNS rebinding.
                $opts[CURLOPT_RESOLVE] = [$check['host'] . ':' . $check['port'] . ':' . $check['ip']];
            }
            curl_setopt_array($ch, $opts);

            $ok = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($tooLarge) {
                $error = 'Kích thước ảnh vượt quá giới hạn 8MB.';
                return null;
            }

            if (in_array($httpCode, [301, 302, 303, 307, 308], true) && $redirectLocation !== '') {
                if (strpos($redirectLocation, '//') === 0) {
                    $scheme = (string) parse_url($currentUrl, PHP_URL_SCHEME);
                    $currentUrl = $scheme . ':' . $redirectLocation;
                } elseif (preg_match('#^https?://#i', $redirectLocation)) {
                    $currentUrl = $redirectLocation;
                } else {
                    $p = parse_url($currentUrl);
                    $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
                    if (!empty($p['port'])) {
                        $origin .= ':' . $p['port'];
                    }
                    $currentUrl = $origin . '/' . ltrim($redirectLocation, '/');
                }
                continue;
            }

            if ($ok === false || $httpCode < 200 || $httpCode >= 300 || $body === '') {
                $error = 'Không tải được ảnh từ URL (HTTP ' . $httpCode . ').';
                return null;
            }

            return $body;
        }

        $error = 'URL ảnh chuyển hướng quá nhiều lần.';
        return null;
    }
}

if (!function_exists('agent_api_store_image_bytes')) {
    /**
     * Lưu raw bytes ảnh vào assets/uploads/media/YYYY/MM/, khử trùng SHA-256,
     * re-encode GD sạch sẽ, nén WebP (nếu bật) và đăng ký vào media_library.
     *
     * @return array{ok:bool, media?:array, error?:string}
     */
    function agent_api_store_image_bytes(PDO $pdo, string $bytes, string $originalName = 'agent-image.png', ?int $uploadedBy = null): array
    {
        $maxSize = 8 * 1024 * 1024;
        $len = strlen($bytes);
        if ($len <= 0 || $len > $maxSize) {
            return ['ok' => false, 'error' => 'Dữ liệu ảnh rỗng hoặc vượt quá giới hạn 8MB.'];
        }

        $imgInfo = @getimagesizefromstring($bytes);
        if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return ['ok' => false, 'error' => 'Dữ liệu gửi lên không phải file ảnh hợp lệ.'];
        }

        $mime = strtolower((string) ($imgInfo['mime'] ?? ''));
        $mimeToExt = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
        ];
        if (!isset($mimeToExt[$mime])) {
            return ['ok' => false, 'error' => 'Định dạng ảnh không được hỗ trợ (chỉ nhận JPG, PNG, GIF, WEBP).'];
        }
        $ext = $mimeToExt[$mime];

        if (function_exists('ensure_media_library_table')) {
            ensure_media_library_table($pdo);
        }

        // Kiểm tra trùng lặp nội dung gốc trong media_library.
        $rawHash = hash('sha256', $bytes);
        try {
            $stDupe = $pdo->prepare("SELECT id, file_path, original_name, mime_type, file_size, width, height, created_at FROM media_library WHERE sha256_hash = ? LIMIT 1");
            $stDupe->execute([$rawHash]);
            $existing = $stDupe->fetch(PDO::FETCH_ASSOC);
            if ($existing && is_file(ROOT_PATH . $existing['file_path'])) {
                return [
                    'ok'    => true,
                    'media' => [
                        'id'            => (int) $existing['id'],
                        'file_path'     => (string) $existing['file_path'],
                        'url'           => BASE_URL . ltrim((string) $existing['file_path'], '/'),
                        'original_name' => (string) $existing['original_name'],
                        'mime_type'     => (string) $existing['mime_type'],
                        'file_size'     => (int) $existing['file_size'],
                        'width'         => (int) $existing['width'],
                        'height'        => (int) $existing['height'],
                        'is_duplicate'  => true,
                    ],
                ];
            }
        } catch (Throwable $e) {
        }

        $ym = date('Y/m');
        $targetDir = ROOT_PATH . 'assets/uploads/media/' . $ym . '/';
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return ['ok' => false, 'error' => 'Không thể tạo thư mục lưu trữ media trên máy chủ.'];
        }

        $baseName = pathinfo($originalName !== '' ? $originalName : 'image', PATHINFO_FILENAME);
        $safeBase = function_exists('create_slug') ? create_slug($baseName) : preg_replace('/[^a-zA-Z0-9_-]/', '-', $baseName);
        $safeBase = trim((string) $safeBase, '-');
        if ($safeBase === '') {
            $safeBase = 'agent-image';
        }
        $safeBase = substr($safeBase, 0, 50);

        $storedName = date('YmdHis') . '-' . bin2hex(random_bytes(5)) . '-' . $safeBase . '.' . $ext;
        $targetPath = $targetDir . $storedName;
        $relativePath = 'assets/uploads/media/' . $ym . '/' . $storedName;

        if (@file_put_contents($targetPath, $bytes, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'Không thể ghi file ảnh lên máy chủ.'];
        }

        // Re-encode bằng GD để diệt payload nhúng trong metadata/cuối file ảnh.
        if (function_exists('imagecreatefromstring') && function_exists('sanitize_uploaded_image')) {
            if (!sanitize_uploaded_image($targetPath, $mime)) {
                @unlink($targetPath);
                return ['ok' => false, 'error' => 'Ảnh không vượt qua bước kiểm tra an toàn (GD decode failed).'];
            }
        }

        // Nén WebP theo cấu hình chung của website.
        $webpEnabled = (get_setting('perf_webp_enabled', '1') === '1');
        if ($webpEnabled && function_exists('compress_to_webp')) {
            $details = null;
            $webpPath = compress_to_webp($targetPath, 82, 1920, $details);
            if (is_string($webpPath) && $webpPath !== $targetPath && is_file($webpPath)) {
                $targetPath = $webpPath;
                $storedName = basename($webpPath);
                $relativePath = 'assets/uploads/media/' . $ym . '/' . $storedName;
                $ext = 'webp';
                $mime = 'image/webp';
                $newInfo = @getimagesize($webpPath);
                if ($newInfo) {
                    $imgInfo = $newInfo;
                }
            }
        }

        $finalSize = (int) @filesize($targetPath);
        $finalHash = (string) @hash_file('sha256', $targetPath);
        $cleanOrigName = basename($originalName !== '' ? $originalName : $storedName);

        $mediaId = 0;
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO media_library
                    (original_name, stored_name, file_path, mime_type, extension, file_size, width, height, sha256_hash, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    file_path = VALUES(file_path),
                    stored_name = VALUES(stored_name),
                    original_name = VALUES(original_name),
                    mime_type = VALUES(mime_type),
                    extension = VALUES(extension),
                    file_size = VALUES(file_size),
                    width = VALUES(width),
                    height = VALUES(height),
                    created_at = CURRENT_TIMESTAMP"
            );
            $stmt->execute([
                $cleanOrigName,
                $storedName,
                $relativePath,
                $mime,
                $ext,
                $finalSize,
                (int) $imgInfo[0],
                (int) $imgInfo[1],
                $finalHash,
                $uploadedBy,
            ]);
            $mediaId = (int) $pdo->lastInsertId();
            if ($mediaId === 0 && $finalHash !== '') {
                $q = $pdo->prepare("SELECT id FROM media_library WHERE sha256_hash = ? LIMIT 1");
                $q->execute([$finalHash]);
                $mediaId = (int) $q->fetchColumn();
            }
        } catch (Throwable $e) {
            error_log('agent_api_store_image_bytes DB error: ' . $e->getMessage());
        }

        return [
            'ok'    => true,
            'media' => [
                'id'            => $mediaId,
                'file_path'     => $relativePath,
                'url'           => BASE_URL . ltrim($relativePath, '/'),
                'original_name' => $cleanOrigName,
                'mime_type'     => $mime,
                'file_size'     => $finalSize,
                'width'         => (int) $imgInfo[0],
                'height'        => (int) $imgInfo[1],
                'is_duplicate'  => false,
            ],
        ];
    }
}

if (!function_exists('agent_api_decode_base64_image')) {
    function agent_api_decode_base64_image(string $b64, ?string &$error = null): ?string
    {
        $b64 = trim($b64);
        if ($b64 === '') {
            $error = 'Chuỗi base64 trống.';
            return null;
        }
        if (preg_match('#^data:image/[a-zA-Z0-9.+-]+;base64,(.*)$#s', $b64, $m)) {
            $b64 = $m[1];
        }
        $b64 = preg_replace('/\s+/', '', $b64);
        if (strlen((string) $b64) > 12 * 1024 * 1024) {
            $error = 'Chuỗi base64 vượt quá giới hạn 8MB ảnh.';
            return null;
        }
        $bytes = base64_decode((string) $b64, true);
        if ($bytes === false || $bytes === '') {
            $error = 'Chuỗi base64 không hợp lệ.';
            return null;
        }
        return $bytes;
    }
}
