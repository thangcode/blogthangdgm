<?php
/**
 * api/agent.php — Cổng REST API thống nhất cho các AI Agent tự động viết bài & quản lý media.
 *
 * Xác thực (chọn 1 trong 2 header):
 *   - X-API-Key: agk_...
 *   - Authorization: Bearer agk_...
 *
 * Các action chính (?action=... hoặc truyền "action" trong JSON body):
 *   - ping              (GET/POST) : Kiểm tra kết nối, quyền của Key và khả năng AI trên web
 *   - openapi           (GET)      : OpenAPI 3.1.0 JSON schema (import nhanh vào Custom GPT / Agent)
 *   - categories        (GET)      : Danh sách chuyên mục đang hoạt động
 *   - tags              (GET)      : Danh sách tags phổ biến
 *   - posts             (GET)      : Danh sách / tìm kiếm bài viết
 *   - post_get          (GET)      : Chi tiết 1 bài viết theo id hoặc slug
 *   - media_upload      (POST)     : Upload ảnh (multipart file, image_base64 hoặc image_url)
 *   - ai_generate_image (POST)     : Nhờ model Tạo ảnh trên web vẽ ảnh từ prompt & lưu Media Library
 *   - post_create       (POST)     : Tạo bài viết mới (hỗ trợ HTML & Markdown, tự tải ảnh ngoài, SEO)
 *   - post_update       (POST/PUT) : Cập nhật bài viết đã có (partial update, tự ghi redirect 301 nếu đổi slug)
 *   - ai_write_enqueue  (POST)     : Đẩy chủ đề vào Hàng đợi Viết bài AI nền của website
 *   - ai_job_status     (GET)      : Kiểm tra tiến độ job viết bài AI nền
 */

$__t0 = microtime(true);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/url-helper.php';
require_once __DIR__ . '/../includes/page-cache.php';
require_once __DIR__ . '/../includes/blog.php';
require_once __DIR__ . '/../includes/agent-api.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/** Đọc dữ liệu đầu vào hợp nhất từ JSON body + $_POST + $_GET. */
function agent_endpoint_read_input(): array
{
    $jsonBody = [];
    $rawBody = (string) @file_get_contents('php://input');
    $ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if ($rawBody !== '' && (strpos($ct, 'application/json') !== false || ($rawBody[0] ?? '') === '{')) {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $jsonBody = $decoded;
        }
    }
    $merged = array_merge($_GET, $_POST, $jsonBody);
    return is_array($merged) ? $merged : [];
}

/** Chuẩn hóa tên action (chấp nhận các biến thể thường gặp từ nhiều Agent khác nhau). */
function agent_endpoint_normalize_action(string $raw, string $method): string
{
    $a = strtolower(trim($raw));
    $map = [
        ''                  => ($method === 'GET' ? 'ping' : ''),
        'ping'              => 'ping',
        'status'            => 'ping',
        'info'              => 'ping',
        'capabilities'      => 'ping',
        'me'                => 'ping',
        'openapi'           => 'openapi',
        'schema'            => 'openapi',
        'spec'              => 'openapi',
        'categories'        => 'categories',
        'categories.list'   => 'categories',
        'list_categories'   => 'categories',
        'tags'              => 'tags',
        'tags.list'         => 'tags',
        'list_tags'         => 'tags',
        'posts'             => 'posts',
        'posts.list'        => 'posts',
        'list_posts'        => 'posts',
        'post_get'          => 'post_get',
        'post'              => 'post_get',
        'posts.get'         => 'post_get',
        'get_post'          => 'post_get',
        'media_upload'      => 'media_upload',
        'media.upload'      => 'media_upload',
        'upload_media'      => 'media_upload',
        'upload_image'      => 'media_upload',
        'ai_generate_image' => 'ai_generate_image',
        'ai_image'          => 'ai_generate_image',
        'ai.image'          => 'ai_generate_image',
        'generate_image'    => 'ai_generate_image',
        'post_create'       => 'post_create',
        'posts.create'      => 'post_create',
        'create_post'       => 'post_create',
        'post_update'       => 'post_update',
        'posts.update'      => 'post_update',
        'update_post'       => 'post_update',
        'ai_write_enqueue'  => 'ai_write_enqueue',
        'ai_write'          => 'ai_write_enqueue',
        'ai.write'          => 'ai_write_enqueue',
        'enqueue_ai_write'  => 'ai_write_enqueue',
        'ai_job_status'     => 'ai_job_status',
        'job_status'        => 'ai_job_status',
        'ai.job_status'     => 'ai_job_status',
    ];
    return $map[$a] ?? $a;
}

/** Kết thúc request, trả JSON chuẩn và ghi vào bảng agent_api_logs. */
function agent_endpoint_respond(
    PDO $pdo,
    array $payload,
    int $httpStatus,
    array $ctx
): void {
    if (!empty($ctx['rate_headers']) && is_array($ctx['rate_headers'])) {
        foreach ($ctx['rate_headers'] as $hk => $hv) {
            header($hk . ': ' . $hv);
        }
    }

    $durationMs = (int) round((microtime(true) - (float) ($ctx['t0'] ?? microtime(true))) * 1000);
    $key = $ctx['key'] ?? null;

    if (empty($ctx['skip_log'])) {
        agent_api_log($pdo, [
            'key_id'           => is_array($key) ? ($key['id'] ?? null) : null,
            'key_name'         => is_array($key) ? (($key['name'] ?? '') . ' (' . ($key['key_prefix'] ?? '') . ')') : '',
            'action'           => (string) ($ctx['action'] ?? ''),
            'method'           => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'endpoint'         => (string) ($_SERVER['REQUEST_URI'] ?? '/api/agent.php'),
            'http_status'      => $httpStatus,
            'resource_type'    => $ctx['resource_type'] ?? null,
            'resource_id'      => $ctx['resource_id'] ?? null,
            'ip_address'       => (string) ($ctx['ip'] ?? ''),
            'request_data'     => $ctx['input'] ?? [],
            'response_message' => (string) ($payload['message'] ?? ($payload['error'] ?? ($payload['success'] ? 'OK' : 'Error'))),
            'duration_ms'      => $durationMs,
        ]);
    }

    http_response_code($httpStatus);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function agent_endpoint_require_scope(PDO $pdo, string $scope, array $ctx): void
{
    $key = $ctx['key'] ?? [];
    if (!agent_api_key_has_scope($key, $scope)) {
        agent_endpoint_respond($pdo, [
            'success' => false,
            'error'   => 'insufficient_scope',
            'message' => 'API Key này không được cấp quyền "' . $scope . '".',
        ], 403, $ctx);
    }
}

function agent_endpoint_require_post_method(PDO $pdo, array $ctx, array $allowed = ['POST']): void
{
    $m = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($m, $allowed, true)) {
        agent_endpoint_respond($pdo, [
            'success' => false,
            'error'   => 'method_not_allowed',
            'message' => 'Action này yêu cầu phương thức HTTP: ' . implode(', ', $allowed) . '.',
        ], 405, $ctx);
    }
}

/** Phân giải danh sách chuyên mục (nhận mảng/chuỗi ID, slug hoặc tên chuyên mục). */
function agent_endpoint_resolve_categories(PDO $pdo, $rawCategories): array
{
    if ($rawCategories === null || $rawCategories === '' || $rawCategories === []) {
        return ['ids' => [], 'unmatched' => []];
    }
    $items = is_array($rawCategories) ? $rawCategories : explode(',', (string) $rawCategories);

    $delSql = (function_exists('has_table_column') && has_table_column($pdo, 'categories', 'deleted_at'))
        ? ' AND deleted_at IS NULL'
        : '';
    try {
        $all = $pdo->query("SELECT id, name, slug FROM categories WHERE status = 1{$delSql}")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $all = [];
    }

    $byId = [];
    $bySlug = [];
    $byName = [];
    foreach ($all as $c) {
        $cid = (int) $c['id'];
        $byId[$cid] = $cid;
        $bySlug[strtolower((string) $c['slug'])] = $cid;
        $byName[mb_strtolower(trim((string) $c['name']), 'UTF-8')] = $cid;
    }

    $matched = [];
    $unmatched = [];
    foreach ($items as $it) {
        if (is_array($it)) {
            $it = $it['id'] ?? ($it['slug'] ?? ($it['name'] ?? ''));
        }
        $s = trim((string) $it);
        if ($s === '') {
            continue;
        }
        $foundId = null;
        if (ctype_digit($s) && isset($byId[(int) $s])) {
            $foundId = $byId[(int) $s];
        } else {
            $slugKey = strtolower($s);
            $nameKey = mb_strtolower($s, 'UTF-8');
            $genSlug = create_slug($s);
            if (isset($bySlug[$slugKey])) {
                $foundId = $bySlug[$slugKey];
            } elseif ($genSlug !== '' && isset($bySlug[$genSlug])) {
                $foundId = $bySlug[$genSlug];
            } elseif (isset($byName[$nameKey])) {
                $foundId = $byName[$nameKey];
            }
        }
        if ($foundId !== null) {
            if (!in_array($foundId, $matched, true)) {
                $matched[] = $foundId;
            }
        } else {
            $unmatched[] = $s;
        }
    }

    return ['ids' => $matched, 'unmatched' => $unmatched];
}

/** Phân giải trạng thái bài viết và áp dụng chính sách force_draft của Cổng / Key. */
function agent_endpoint_resolve_status($rawStatus, array $keyRow, array $apiSettings, int $defaultStatus = 1): array
{
    $requested = $defaultStatus;
    if ($rawStatus !== null && $rawStatus !== '') {
        $s = strtolower(trim((string) $rawStatus));
        if (in_array($s, ['1', 'publish', 'published', 'public', 'active'], true)) {
            $requested = 1;
        } elseif (in_array($s, ['0', 'draft', 'nhap'], true)) {
            $requested = 0;
        } elseif (in_array($s, ['2', 'pending', 'hidden'], true)) {
            $requested = 2;
        }
    }

    $mustDraft = ($apiSettings['post_policy'] === 'force_draft') || ((int) ($keyRow['force_draft'] ?? 0) === 1);
    $effective = ($mustDraft && $requested === 1) ? 0 : $requested;

    $labels = [0 => 'draft', 1 => 'published', 2 => 'hidden'];
    return [
        'status'       => $effective,
        'status_label' => $labels[$effective] ?? 'draft',
        'forced_draft' => ($effective !== $requested),
    ];
}

/**
 * Xử lý ảnh đại diện (thumbnail): nhận file multipart, chuỗi base64, path nội bộ,
 * URL của chính site hoặc tự động tải URL ảnh ngoài về Media Library.
 */
function agent_endpoint_resolve_thumbnail(PDO $pdo, array $input, int $ownerId, bool $canMedia, string $fallbackName, ?string &$err = null): ?string
{
    // 1) File multipart 'thumbnail'
    if (isset($_FILES['thumbnail']) && is_array($_FILES['thumbnail']) && (int) ($_FILES['thumbnail']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        if (!$canMedia) {
            $err = 'API Key không có quyền "media" để upload file ảnh đại diện.';
            return null;
        }
        $bytes = @file_get_contents((string) $_FILES['thumbnail']['tmp_name']);
        if ($bytes === false) {
            $err = 'Không đọc được file thumbnail upload.';
            return null;
        }
        $res = agent_api_store_image_bytes($pdo, $bytes, (string) ($_FILES['thumbnail']['name'] ?? $fallbackName), $ownerId);
        if (!$res['ok']) {
            $err = $res['error'] ?? 'Lỗi lưu thumbnail.';
            return null;
        }
        return (string) $res['media']['file_path'];
    }

    // 2) Chuỗi thumbnail_base64
    if (!empty($input['thumbnail_base64']) && is_string($input['thumbnail_base64'])) {
        if (!$canMedia) {
            $err = 'API Key không có quyền "media" để upload thumbnail_base64.';
            return null;
        }
        $b64Err = null;
        $bytes = agent_api_decode_base64_image($input['thumbnail_base64'], $b64Err);
        if ($bytes === null) {
            $err = $b64Err ?? 'thumbnail_base64 không hợp lệ.';
            return null;
        }
        $res = agent_api_store_image_bytes($pdo, $bytes, $fallbackName . '.png', $ownerId);
        if (!$res['ok']) {
            $err = $res['error'] ?? 'Lỗi lưu thumbnail_base64.';
            return null;
        }
        return (string) $res['media']['file_path'];
    }

    // 3) Chuỗi thumbnail / thumbnail_url
    $raw = null;
    if (array_key_exists('thumbnail', $input)) {
        $raw = trim((string) $input['thumbnail']);
    } elseif (array_key_exists('thumbnail_url', $input)) {
        $raw = trim((string) $input['thumbnail_url']);
    }
    if ($raw === null) {
        return null; // Không truyền -> không thay đổi
    }
    if ($raw === '') {
        return ''; // Truyền rỗng -> xóa thumbnail
    }

    // Nếu là URL thuộc chính domain hiện tại -> rút về đường dẫn tương đối.
    if (stripos($raw, BASE_URL) === 0) {
        $raw = substr($raw, strlen(BASE_URL));
    }

    // Nếu là URL ngoài -> tự tải về Media Library để không hỏng ảnh hotlink / link tạm.
    if (preg_match('#^https?://#i', $raw)) {
        if (!$canMedia) {
            $err = 'API Key cần quyền "media" để tự tải ảnh thumbnail từ URL bên ngoài.';
            return null;
        }
        $fetchErr = null;
        $bytes = agent_api_fetch_remote_image_bytes($raw, $fetchErr);
        if ($bytes === null) {
            $err = $fetchErr ?? 'Không tải được ảnh thumbnail từ URL.';
            return null;
        }
        $urlPath = (string) parse_url($raw, PHP_URL_PATH);
        $fname = basename($urlPath) ?: ($fallbackName . '.jpg');
        $res = agent_api_store_image_bytes($pdo, $bytes, $fname, $ownerId);
        if (!$res['ok']) {
            $err = $res['error'] ?? 'Lỗi lưu ảnh thumbnail tải từ URL.';
            return null;
        }
        return (string) $res['media']['file_path'];
    }

    // Đường dẫn nội bộ: phải nằm trong assets/uploads/ và không chứa '..'
    $rel = ltrim(str_replace('\\', '/', $raw), '/');
    if (strpos($rel, '..') !== false || strpos($rel, 'assets/uploads/') !== 0) {
        $err = 'Đường dẫn thumbnail nội bộ phải bắt đầu bằng assets/uploads/.';
        return null;
    }
    return $rel;
}

/**
 * Tự tải các ảnh <img src="https://..."> bên ngoài trong nội dung bài về Media Library (tối đa 6 ảnh/bài).
 * Tránh trường hợp link ảnh tạm (như DALL-E) hết hạn sau vài giờ.
 */
function agent_endpoint_localize_content_images(PDO $pdo, string $html, int $ownerId, string $titleSlug, array &$warnings): string
{
    if ($html === '' || stripos($html, '<img') === false) {
        return $html;
    }
    $baseHost = strtolower((string) parse_url(BASE_URL, PHP_URL_HOST));
    $downloadedMap = [];
    $count = 0;

    return (string) preg_replace_callback('/(<img\b[^>]*\bsrc\s*=\s*)(["\'])(https?:\/\/[^"\']+)\2/i', static function ($m) use ($pdo, $ownerId, $titleSlug, $baseHost, &$downloadedMap, &$count, &$warnings) {
        $prefix = $m[1];
        $quote = $m[2];
        $url = trim(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        $imgHost = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($imgHost === '' || $imgHost === $baseHost) {
            // Nếu là URL tuyệt đối của chính site -> chuyển về đường dẫn tương đối gốc /assets/uploads/...
            if ($imgHost === $baseHost && stripos($url, BASE_URL) === 0) {
                $rel = '/' . ltrim(substr($url, strlen(BASE_URL)), '/');
                return $prefix . $quote . htmlspecialchars($rel, ENT_QUOTES, 'UTF-8') . $quote;
            }
            return $m[0];
        }

        if (isset($downloadedMap[$url])) {
            return $prefix . $quote . htmlspecialchars($downloadedMap[$url], ENT_QUOTES, 'UTF-8') . $quote;
        }
        if ($count >= 6) {
            return $m[0];
        }
        $count++;

        $fetchErr = null;
        $bytes = agent_api_fetch_remote_image_bytes($url, $fetchErr);
        if ($bytes === null) {
            $warnings[] = 'Không thể tải ảnh ngoài về máy chủ (' . $url . '): ' . ($fetchErr ?? 'lỗi mạng');
            return $m[0];
        }

        $fname = basename((string) parse_url($url, PHP_URL_PATH)) ?: ($titleSlug . '-' . $count . '.jpg');
        $stored = agent_api_store_image_bytes($pdo, $bytes, $fname, $ownerId);
        if (!$stored['ok']) {
            $warnings[] = 'Không thể lưu ảnh ngoài (' . $url . '): ' . ($stored['error'] ?? 'lỗi lưu file');
            return $m[0];
        }

        $localUrl = BASE_URL . ltrim((string) $stored['media']['file_path'], '/');
        $downloadedMap[$url] = $localUrl;
        return $prefix . $quote . htmlspecialchars($localUrl, ENT_QUOTES, 'UTF-8') . $quote;
    }, $html);
}

/** Chuẩn hóa dữ liệu 1 bài viết trả về qua JSON API. */
function agent_endpoint_format_post(PDO $pdo, array $row, bool $includeContent = false): array
{
    $id = (int) $row['id'];
    $slug = (string) ($row['slug'] ?? '');
    $statusInt = (int) ($row['status'] ?? 0);
    $statusLabels = [0 => 'draft', 1 => 'published', 2 => 'hidden'];
    $thumb = trim((string) ($row['thumbnail'] ?? ''));

    $out = [
        'id'                  => $id,
        'title'               => (string) ($row['title'] ?? ''),
        'slug'                => $slug,
        'url'                 => $slug !== '' ? postUrl($slug, true) : '',
        'edit_url'            => BASE_URL . 'admin/posts/edit.php?id=' . $id,
        'status'              => $statusInt,
        'status_label'        => $statusLabels[$statusInt] ?? 'draft',
        'summary'             => (string) ($row['summary'] ?? ''),
        'thumbnail'           => $thumb,
        'thumbnail_url'       => $thumb !== '' ? get_image_url($thumb, 'post') : '',
        'thumbnail_alt'       => (string) ($row['thumbnail_alt'] ?? ''),
        'author_name'         => (string) ($row['author_name'] ?? ''),
        'schema_type'         => (string) ($row['schema_type'] ?? 'BlogPosting'),
        'meta_title'          => (string) ($row['meta_title'] ?? ''),
        'meta_description'    => (string) ($row['meta_description'] ?? ''),
        'meta_keywords'       => (string) ($row['meta_keywords'] ?? ''),
        'focus_keyword'       => (string) ($row['focus_keyword'] ?? ''),
        'primary_category_id' => $row['primary_category_id'] !== null ? (int) $row['primary_category_id'] : null,
        'categories'          => blog_post_categories($pdo, $id),
        'tags'                => blog_post_tags($pdo, $id),
        'views'               => (int) ($row['views'] ?? 0),
        'created_at'          => (string) ($row['created_at'] ?? ''),
        'updated_at'          => (string) ($row['updated_at'] ?? ''),
    ];
    if ($includeContent) {
        $out['content'] = (string) ($row['content'] ?? '');
    }
    return $out;
}

/** Sinh OpenAPI 3.1.0 JSON spec khớp với BASE_URL hiện tại. */
function agent_endpoint_openapi_spec(): array
{
    $endpointUrl = BASE_URL . 'api/agent.php';
    $siteName = get_setting('site_name', 'Blog');
    return [
        'openapi' => '3.1.0',
        'info'    => [
            'title'       => $siteName . ' — Agent Publishing API',
            'version'     => '1.0.0',
            'description' => 'Cổng REST API cho phép các AI Agent lấy danh mục, tạo/upload ảnh và tạo/cập nhật bài viết chuẩn SEO trên website.',
        ],
        'servers' => [
            ['url' => rtrim(BASE_URL, '/')],
        ],
        'components' => [
            'securitySchemes' => [
                'ApiKeyHeader' => [
                    'type' => 'apiKey',
                    'in'   => 'header',
                    'name' => 'X-API-Key',
                ],
                'BearerAuth' => [
                    'type'   => 'http',
                    'scheme' => 'bearer',
                ],
            ],
        ],
        'security' => [
            ['ApiKeyHeader' => []],
            ['BearerAuth' => []],
        ],
        'paths' => [
            '/api/agent.php' => [
                'get' => [
                    'operationId' => 'agentGetAction',
                    'summary'     => 'Truy vấn thông tin (ping, categories, tags, posts, post_get, ai_job_status)',
                    'parameters'  => [
                        [
                            'name'        => 'action',
                            'in'          => 'query',
                            'required'    => true,
                            'schema'      => ['type' => 'string', 'enum' => ['ping', 'categories', 'tags', 'posts', 'post_get', 'ai_job_status']],
                            'description' => 'Hành động cần gọi.',
                        ],
                        ['name' => 'id', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer']],
                        ['name' => 'slug', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
                        ['name' => 'search', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
                        ['name' => 'page', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer']],
                        ['name' => 'job_id', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'JSON response']],
                ],
                'post' => [
                    'operationId' => 'agentPostAction',
                    'summary'     => 'Thực thi tác vụ (media_upload, ai_generate_image, post_create, post_update, ai_write_enqueue)',
                    'parameters'  => [
                        [
                            'name'     => 'action',
                            'in'       => 'query',
                            'required' => true,
                            'schema'   => ['type' => 'string', 'enum' => ['media_upload', 'ai_generate_image', 'post_create', 'post_update', 'ai_write_enqueue']],
                        ],
                    ],
                    'requestBody' => [
                        'required' => true,
                        'content'  => [
                            'application/json' => [
                                'schema' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'title'            => ['type' => 'string', 'description' => 'Tiêu đề bài viết'],
                                        'content'          => ['type' => 'string', 'description' => 'Nội dung bài viết (HTML hoặc Markdown, bắt đầu từ H2)'],
                                        'content_format'   => ['type' => 'string', 'enum' => ['auto', 'html', 'markdown']],
                                        'summary'          => ['type' => 'string', 'description' => 'Tóm tắt ngắn 2-3 câu'],
                                        'slug'             => ['type' => 'string', 'description' => 'Slug URL tùy chọn'],
                                        'status'           => ['type' => 'string', 'enum' => ['draft', 'published'], 'description' => 'Trạng thái bài viết'],
                                        'categories'       => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Danh sách ID, slug hoặc tên chuyên mục'],
                                        'tags'             => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Danh sách tên tag'],
                                        'thumbnail'        => ['type' => 'string', 'description' => 'file_path từ media_upload hoặc URL ảnh'],
                                        'thumbnail_alt'    => ['type' => 'string'],
                                        'meta_title'       => ['type' => 'string'],
                                        'meta_description' => ['type' => 'string'],
                                        'focus_keyword'    => ['type' => 'string'],
                                        'idempotency_key'  => ['type' => 'string', 'description' => 'Khóa chống tạo trùng bài khi retry'],
                                        'image_url'        => ['type' => 'string', 'description' => 'URL ảnh cần upload (cho media_upload)'],
                                        'image_base64'     => ['type' => 'string', 'description' => 'Ảnh dạng base64 (cho media_upload)'],
                                        'prompt'           => ['type' => 'string', 'description' => 'Mô tả ảnh cần vẽ (cho ai_generate_image)'],
                                        'topic'            => ['type' => 'string', 'description' => 'Chủ đề viết bài (cho ai_write_enqueue)'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'responses' => ['200' => ['description' => 'JSON response'], '201' => ['description' => 'Created']],
                ],
            ],
        ],
        'x-endpoint' => $endpointUrl,
    ];
}

/* ============================================================================
 * ENTRYPOINT ROUTING
 * ========================================================================== */

agent_api_ensure_schema($pdo);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$input = agent_endpoint_read_input();
$action = agent_endpoint_normalize_action((string) ($input['action'] ?? ''), $method);

// OpenAPI schema: cho phép công cụ Agent (như Custom GPT) đọc schema khi cổng đang bật.
if ($action === 'openapi') {
    $settings = agent_api_settings();
    if (!$settings['enabled']) {
        http_response_code(503);
        echo json_encode(['success' => false, 'error' => 'api_disabled', 'message' => 'Cổng Agent API hiện đang tắt.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(agent_endpoint_openapi_spec(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// Xác thực API Key cho tất cả các action còn lại.
$auth = agent_api_authenticate($pdo);
$ctx = [
    't0'           => $__t0,
    'action'       => $action !== '' ? $action : 'unknown',
    'input'        => $input,
    'ip'           => $auth['ip'] ?? '',
    'key'          => $auth['key'] ?? null,
    'settings'     => $auth['settings'] ?? agent_api_settings(),
    'rate_headers' => $auth['rate_headers'] ?? [],
];

if (!$auth['ok']) {
    $ctx['action'] = $action !== '' ? $action : ('auth.' . ($auth['code'] ?? 'failed'));
    agent_endpoint_respond($pdo, [
        'success' => false,
        'error'   => $auth['code'] ?? 'unauthorized',
        'message' => $auth['message'] ?? 'Xác thực API thất bại.',
    ], (int) ($auth['http'] ?? 401), $ctx);
}

$keyRow = $auth['key'];
$apiSettings = $auth['settings'];
$ownerId = agent_api_resolve_owner_id($pdo, $keyRow);

switch ($action) {
    /* ------------------------------------------------------------------------
     * 1. PING / CAPABILITIES
     * ---------------------------------------------------------------------- */
    case 'ping':
        require_once __DIR__ . '/../includes/llm.php';
        require_once __DIR__ . '/../includes/ai-jobs.php';
        $mustDraft = ($apiSettings['post_policy'] === 'force_draft') || ((int) ($keyRow['force_draft'] ?? 0) === 1);
        agent_endpoint_respond($pdo, [
            'success'      => true,
            'message'      => 'Kết nối cổng Agent API thành công.',
            'site'         => [
                'name'     => get_setting('site_name', 'Blog'),
                'base_url' => BASE_URL,
                'endpoint' => BASE_URL . 'api/agent.php',
                'openapi'  => BASE_URL . 'api/agent.php?action=openapi',
            ],
            'agent_key'    => [
                'id'             => (int) $keyRow['id'],
                'name'           => (string) $keyRow['name'],
                'prefix'         => (string) $keyRow['key_prefix'],
                'scopes'         => agent_api_key_scopes_list($keyRow),
                'force_draft'    => $mustDraft,
                'default_author' => trim((string) ($keyRow['default_author'] ?? '')) ?: $apiSettings['default_author'],
            ],
            'capabilities' => [
                'content_formats'          => ['html', 'markdown', 'auto'],
                'media_upload_modes'       => ['multipart_file', 'image_base64', 'image_url'],
                'ai_image_available'       => function_exists('llm_feature_available') ? llm_feature_available('image') : false,
                'ai_write_queue_available' => (function_exists('llm_feature_available') && llm_feature_available('write') && function_exists('ai_jobs_schema_ready') && ai_jobs_schema_ready($pdo)),
            ],
            'actions'      => [
                'ping', 'openapi', 'categories', 'tags', 'posts', 'post_get',
                'media_upload', 'ai_generate_image', 'post_create', 'post_update',
                'ai_write_enqueue', 'ai_job_status',
            ],
        ], 200, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 2. CATEGORIES
     * ---------------------------------------------------------------------- */
    case 'categories':
        agent_endpoint_require_scope($pdo, 'read', $ctx);
        $delSql = (function_exists('has_table_column') && has_table_column($pdo, 'categories', 'deleted_at'))
            ? ' AND c.deleted_at IS NULL'
            : '';
        $rows = [];
        try {
            $sql = "SELECT c.id, c.name, c.slug, c.parent_id, c.description,
                           (SELECT COUNT(*) FROM post_categories pc JOIN posts p ON p.id = pc.post_id AND p.status = 1 AND p.deleted_at IS NULL WHERE pc.category_id = c.id) AS post_count
                    FROM categories c
                    WHERE c.status = 1{$delSql}
                    ORDER BY c.parent_id ASC, c.name ASC";
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $rows[] = [
                    'id'          => (int) $c['id'],
                    'name'        => (string) $c['name'],
                    'slug'        => (string) $c['slug'],
                    'parent_id'   => $c['parent_id'] !== null ? (int) $c['parent_id'] : null,
                    'description' => (string) ($c['description'] ?? ''),
                    'post_count'  => (int) ($c['post_count'] ?? 0),
                    'url'         => categoryUrl((string) $c['slug'], true),
                ];
            }
        } catch (Throwable $e) {
        }
        agent_endpoint_respond($pdo, [
            'success'    => true,
            'count'      => count($rows),
            'categories' => $rows,
        ], 200, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 3. TAGS
     * ---------------------------------------------------------------------- */
    case 'tags':
        agent_endpoint_require_scope($pdo, 'read', $ctx);
        $limit = max(1, min(200, (int) ($input['limit'] ?? 100)));
        $rows = [];
        try {
            $sql = "SELECT t.id, t.name, t.slug, COUNT(pt.post_id) AS post_count
                    FROM tags t
                    LEFT JOIN post_tags pt ON pt.tag_id = t.id
                    GROUP BY t.id
                    ORDER BY post_count DESC, t.name ASC
                    LIMIT {$limit}";
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $t) {
                $rows[] = [
                    'id'         => (int) $t['id'],
                    'name'       => (string) $t['name'],
                    'slug'       => (string) $t['slug'],
                    'post_count' => (int) ($t['post_count'] ?? 0),
                    'url'        => tagUrl((string) $t['slug'], true),
                ];
            }
        } catch (Throwable $e) {
        }
        agent_endpoint_respond($pdo, [
            'success' => true,
            'count'   => count($rows),
            'tags'    => $rows,
        ], 200, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 4. LIST POSTS
     * ---------------------------------------------------------------------- */
    case 'posts':
        agent_endpoint_require_scope($pdo, 'read', $ctx);
        $page = max(1, (int) ($input['page'] ?? 1));
        $limit = max(1, min(50, (int) ($input['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $where = ['p.deleted_at IS NULL'];
        $params = [];

        if (isset($input['status']) && $input['status'] !== '' && $input['status'] !== 'all') {
            $sMap = ['draft' => 0, 'published' => 1, 'publish' => 1, 'hidden' => 2];
            $stRaw = strtolower(trim((string) $input['status']));
            $stVal = $sMap[$stRaw] ?? (is_numeric($stRaw) ? (int) $stRaw : null);
            if ($stVal !== null && in_array($stVal, [0, 1, 2], true)) {
                $where[] = 'p.status = ?';
                $params[] = $stVal;
            }
        }

        $search = trim((string) ($input['search'] ?? $input['q'] ?? ''));
        if ($search !== '') {
            $where[] = '(p.title LIKE ? OR p.slug LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }

        $catFilter = trim((string) ($input['category'] ?? $input['category_id'] ?? ''));
        $joinSql = '';
        if ($catFilter !== '') {
            $resolvedCat = agent_endpoint_resolve_categories($pdo, $catFilter);
            if (!empty($resolvedCat['ids'])) {
                $joinSql = ' JOIN post_categories pc ON pc.post_id = p.id ';
                $where[] = 'pc.category_id = ?';
                $params[] = (int) $resolvedCat['ids'][0];
            } else {
                $where[] = '1 = 0';
            }
        }

        $whereSql = implode(' AND ', $where);
        $cntStmt = $pdo->prepare("SELECT COUNT(DISTINCT p.id) FROM posts p {$joinSql} WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $listStmt = $pdo->prepare("SELECT DISTINCT p.* FROM posts p {$joinSql} WHERE {$whereSql} ORDER BY p.id DESC LIMIT {$limit} OFFSET {$offset}");
        $listStmt->execute($params);
        $posts = [];
        foreach ($listStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $posts[] = agent_endpoint_format_post($pdo, $row, false);
        }

        agent_endpoint_respond($pdo, [
            'success'    => true,
            'page'       => $page,
            'limit'      => $limit,
            'total'      => $total,
            'total_page' => (int) ceil($total / $limit),
            'posts'      => $posts,
        ], 200, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 5. GET SINGLE POST
     * ---------------------------------------------------------------------- */
    case 'post_get':
        agent_endpoint_require_scope($pdo, 'read', $ctx);
        $id = (int) ($input['id'] ?? $input['post_id'] ?? 0);
        $slug = trim((string) ($input['slug'] ?? ''), '/');
        if ($id <= 0 && $slug === '') {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_input',
                'message' => 'Vui lòng truyền id hoặc slug của bài viết.',
            ], 400, $ctx);
        }

        if ($id > 0) {
            $st = $pdo->prepare("SELECT * FROM posts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $st->execute([$id]);
        } else {
            $st = $pdo->prepare("SELECT * FROM posts WHERE slug = ? AND deleted_at IS NULL LIMIT 1");
            $st->execute([$slug]);
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'not_found',
                'message' => 'Không tìm thấy bài viết.',
            ], 404, $ctx);
        }

        $ctx['resource_type'] = 'post';
        $ctx['resource_id'] = (int) $row['id'];
        agent_endpoint_respond($pdo, [
            'success' => true,
            'post'    => agent_endpoint_format_post($pdo, $row, true),
        ], 200, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 6. MEDIA UPLOAD (Multipart / Base64 / Remote URL)
     * ---------------------------------------------------------------------- */
    case 'media_upload':
        agent_endpoint_require_post_method($pdo, $ctx, ['POST']);
        agent_endpoint_require_scope($pdo, 'media', $ctx);

        $altText = trim((string) ($input['alt'] ?? $input['title'] ?? ''));
        $filename = trim((string) ($input['filename'] ?? ''));
        $bytes = null;

        // Cách 1: Multipart file ('file' hoặc phần tử đầu của 'files')
        if (isset($_FILES['file']) && is_array($_FILES['file']) && (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $bytes = @file_get_contents((string) $_FILES['file']['tmp_name']);
            if ($filename === '') {
                $filename = (string) ($_FILES['file']['name'] ?? 'upload.png');
            }
        } elseif (isset($_FILES['files']) && is_array($_FILES['files'])) {
            $tmp = is_array($_FILES['files']['tmp_name']) ? ($_FILES['files']['tmp_name'][0] ?? '') : $_FILES['files']['tmp_name'];
            $errCode = is_array($_FILES['files']['error']) ? (int) ($_FILES['files']['error'][0] ?? UPLOAD_ERR_NO_FILE) : (int) ($_FILES['files']['error'] ?? UPLOAD_ERR_NO_FILE);
            $orig = is_array($_FILES['files']['name']) ? (string) ($_FILES['files']['name'][0] ?? '') : (string) ($_FILES['files']['name'] ?? '');
            if ($errCode === UPLOAD_ERR_OK && $tmp !== '') {
                $bytes = @file_get_contents((string) $tmp);
                if ($filename === '') {
                    $filename = $orig !== '' ? $orig : 'upload.png';
                }
            }
        }

        // Cách 2: Base64 trong JSON/POST
        if ($bytes === null && !empty($input['image_base64'])) {
            $b64Err = null;
            $bytes = agent_api_decode_base64_image((string) $input['image_base64'], $b64Err);
            if ($bytes === null) {
                agent_endpoint_respond($pdo, [
                    'success' => false,
                    'error'   => 'invalid_base64',
                    'message' => $b64Err ?? 'Dữ liệu image_base64 không hợp lệ.',
                ], 400, $ctx);
            }
        }

        // Cách 3: Tải từ image_url công khai (có chống SSRF)
        if ($bytes === null && !empty($input['image_url'])) {
            $remoteUrl = trim((string) $input['image_url']);
            $fetchErr = null;
            $bytes = agent_api_fetch_remote_image_bytes($remoteUrl, $fetchErr);
            if ($bytes === null) {
                agent_endpoint_respond($pdo, [
                    'success' => false,
                    'error'   => 'remote_fetch_failed',
                    'message' => $fetchErr ?? 'Không tải được ảnh từ image_url.',
                ], 400, $ctx);
            }
            if ($filename === '') {
                $filename = basename((string) parse_url($remoteUrl, PHP_URL_PATH)) ?: 'remote-image.jpg';
            }
        }

        if ($bytes === null || $bytes === '') {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'missing_image',
                'message' => 'Vui lòng gửi ảnh qua trường multipart "file", hoặc JSON "image_base64", hoặc "image_url".',
            ], 400, $ctx);
        }

        if ($filename === '') {
            $filename = ($altText !== '' ? create_slug($altText) : 'agent-image') . '.png';
        }

        $stored = agent_api_store_image_bytes($pdo, $bytes, $filename, $ownerId);
        if (!$stored['ok']) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'upload_failed',
                'message' => $stored['error'] ?? 'Không lưu được ảnh lên Media Library.',
            ], 400, $ctx);
        }

        $media = $stored['media'];
        $media['alt'] = $altText;
        $media['html_embed'] = '<figure style="margin:1.5rem 0;text-align:center"><img src="'
            . htmlspecialchars($media['url'], ENT_QUOTES, 'UTF-8') . '" alt="'
            . htmlspecialchars($altText, ENT_QUOTES, 'UTF-8')
            . '" loading="lazy" style="max-width:100%;height:auto;border-radius:8px"></figure>';

        $ctx['resource_type'] = 'media';
        $ctx['resource_id'] = (int) ($media['id'] ?? 0);
        agent_endpoint_respond($pdo, [
            'success' => true,
            'message' => 'Upload ảnh lên Media Library thành công.',
            'media'   => $media,
        ], 201, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 7. AI GENERATE IMAGE (Dùng model Tạo ảnh đã cấu hình trên website)
     * ---------------------------------------------------------------------- */
    case 'ai_generate_image':
        agent_endpoint_require_post_method($pdo, $ctx, ['POST']);
        agent_endpoint_require_scope($pdo, 'ai', $ctx);
        agent_endpoint_require_scope($pdo, 'media', $ctx);

        require_once __DIR__ . '/../includes/llm.php';
        if (!llm_feature_available('image')) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'ai_image_not_configured',
                'message' => 'Website chưa cấu hình model Tạo ảnh trong Admin > Cấu hình AI. Agent có thể tự tạo ảnh bên ngoài rồi gọi action=media_upload.',
            ], 503, $ctx);
        }

        $prompt = trim((string) ($input['prompt'] ?? ''));
        if ($prompt === '') {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_input',
                'message' => 'Vui lòng truyền "prompt" mô tả ảnh cần tạo.',
            ], 400, $ctx);
        }
        $prompt = mb_substr($prompt, 0, 2000, 'UTF-8');
        $altText = trim((string) ($input['alt'] ?? $input['title'] ?? ''));
        $allowedSizes = ['1024x1024', '1792x1024', '1024x1792', '1536x1024', '1024x1536', '512x512'];
        $size = trim((string) ($input['size'] ?? ''));
        $opts = ['timeout' => 120.0];
        if ($size !== '' && in_array($size, $allowedSizes, true)) {
            $opts['size'] = $size;
        }

        $gen = llm_call_feature('image', [['role' => 'user', 'content' => $prompt]], $opts);
        db_ensure_alive($pdo);
        if (empty($gen['ok'])) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => (string) ($gen['code'] ?? 'ai_generation_failed'),
                'message' => (string) ($gen['error'] ?? 'Dịch vụ tạo ảnh AI không thành công.'),
            ], 502, $ctx);
        }

        $imgSource = trim((string) ($gen['image_url'] ?? ''));
        $bytes = null;
        $imgErr = null;
        if (strncasecmp($imgSource, 'data:image/', 11) === 0) {
            $bytes = agent_api_decode_base64_image($imgSource, $imgErr);
        } elseif (preg_match('#^https?://#i', $imgSource)) {
            $bytes = agent_api_fetch_remote_image_bytes($imgSource, $imgErr);
        }

        if ($bytes === null) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'ai_image_download_failed',
                'message' => $imgErr ?? 'Model đã trả kết quả nhưng không tải được dữ liệu ảnh.',
            ], 502, $ctx);
        }

        $slugName = create_slug($altText !== '' ? $altText : mb_substr($prompt, 0, 50, 'UTF-8')) ?: 'ai-generated';
        $stored = agent_api_store_image_bytes($pdo, $bytes, $slugName . '.png', $ownerId);
        if (!$stored['ok']) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'storage_failed',
                'message' => $stored['error'] ?? 'Không lưu được ảnh AI vào Media Library.',
            ], 500, $ctx);
        }

        $media = $stored['media'];
        $media['alt'] = $altText;
        $media['model_used'] = (string) ($gen['model_used'] ?? '');
        $media['html_embed'] = '<figure style="margin:1.5rem 0;text-align:center"><img src="'
            . htmlspecialchars($media['url'], ENT_QUOTES, 'UTF-8') . '" alt="'
            . htmlspecialchars($altText, ENT_QUOTES, 'UTF-8')
            . '" loading="lazy" style="max-width:100%;height:auto;border-radius:8px"></figure>';

        $ctx['resource_type'] = 'media';
        $ctx['resource_id'] = (int) ($media['id'] ?? 0);
        agent_endpoint_respond($pdo, [
            'success' => true,
            'message' => 'Tạo ảnh AI và lưu vào Media Library thành công.',
            'media'   => $media,
        ], 201, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 8. CREATE POST
     * ---------------------------------------------------------------------- */
    case 'post_create':
        agent_endpoint_require_post_method($pdo, $ctx, ['POST']);
        agent_endpoint_require_scope($pdo, 'post:create', $ctx);

        $title = trim(strip_tags((string) ($input['title'] ?? '')));
        $rawContent = (string) ($input['content'] ?? '');
        if ($title === '' || trim($rawContent) === '') {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_input',
                'message' => 'Trường "title" và "content" là bắt buộc.',
            ], 400, $ctx);
        }
        $title = mb_substr($title, 0, 255, 'UTF-8');

        // Idempotency: nếu Agent gửi idempotency_key (hoặc external_id), trả lại bài cũ nếu đã tạo.
        $idemRaw = trim((string) ($input['idempotency_key'] ?? $input['external_id'] ?? ''));
        $importToken = null;
        if ($idemRaw !== '') {
            $importToken = hash('sha256', 'agent-api:' . (int) $keyRow['id'] . ':' . $idemRaw);
            $stExist = $pdo->prepare("SELECT * FROM posts WHERE ai_import_token = ? AND deleted_at IS NULL LIMIT 1");
            $stExist->execute([$importToken]);
            $existingPost = $stExist->fetch(PDO::FETCH_ASSOC);
            if ($existingPost) {
                $ctx['resource_type'] = 'post';
                $ctx['resource_id'] = (int) $existingPost['id'];
                agent_endpoint_respond($pdo, [
                    'success'   => true,
                    'duplicate' => true,
                    'message'   => 'Bài viết với idempotency_key này đã tồn tại, trả về bản ghi đã tạo.',
                    'post'      => agent_endpoint_format_post($pdo, $existingPost, false),
                ], 200, $ctx);
            }
        }

        $warnings = [];
        $contentFormat = (string) ($input['content_format'] ?? 'auto');
        $content = agent_api_prepare_content($rawContent, $contentFormat);

        $slugBase = !empty($input['slug']) ? create_slug((string) $input['slug']) : create_slug($title);
        if ($slugBase === '') {
            $slugBase = 'bai-viet-' . date('YmdHis');
        }
        $slugBase = mb_substr($slugBase, 0, 220, 'UTF-8');
        $slug = $slugBase;
        $chkSlug = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE slug = ?");
        $chkSlug->execute([$slug]);
        if ((int) $chkSlug->fetchColumn() > 0) {
            $slug = $slugBase . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
        }

        $canMedia = agent_api_key_has_scope($keyRow, 'media');
        $localizeImages = !array_key_exists('localize_images', $input)
            ? $canMedia
            : !in_array($input['localize_images'], [false, 0, '0', 'false'], true);
        if ($localizeImages && $canMedia) {
            $content = agent_endpoint_localize_content_images($pdo, $content, $ownerId, $slug, $warnings);
        }

        $summary = trim(strip_tags((string) ($input['summary'] ?? $input['excerpt'] ?? '')));
        if ($summary === '') {
            $plainText = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $summary = mb_substr($plainText, 0, 220, 'UTF-8');
        }

        $statusInfo = agent_endpoint_resolve_status($input['status'] ?? 1, $keyRow, $apiSettings, 1);
        if ($statusInfo['forced_draft']) {
            $warnings[] = 'Chính sách bảo mật hiện tại chuyển bài viết về trạng thái Nháp (draft) để quản trị viên duyệt.';
        }

        $schemaType = in_array($input['schema_type'] ?? '', ['Article', 'BlogPosting', 'NewsArticle'], true)
            ? (string) $input['schema_type']
            : 'BlogPosting';
        $sidebarMode = in_array($input['sidebar_mode'] ?? '', ['default', 'show', 'hide'], true)
            ? (string) $input['sidebar_mode']
            : 'default';
        $sidebarPos = in_array($input['sidebar_position'] ?? '', ['default', 'left', 'right'], true)
            ? (string) $input['sidebar_position']
            : 'default';

        $defaultKeyAuthor = trim((string) ($keyRow['default_author'] ?? '')) ?: $apiSettings['default_author'];
        $authorName = mb_substr(trim(strip_tags((string) ($input['author_name'] ?? $defaultKeyAuthor))), 0, 150, 'UTF-8');
        if ($authorName === '') {
            $authorName = $defaultKeyAuthor;
        }

        $thumbErr = null;
        $thumbnail = agent_endpoint_resolve_thumbnail($pdo, $input, $ownerId, $canMedia, $slug, $thumbErr);
        if ($thumbErr !== null) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_thumbnail',
                'message' => $thumbErr,
            ], 400, $ctx);
        }
        $thumbnail = (string) ($thumbnail ?? '');
        $thumbnailAlt = mb_substr(trim(strip_tags((string) ($input['thumbnail_alt'] ?? $title))), 0, 255, 'UTF-8');

        $metaTitle = mb_substr(trim(strip_tags((string) ($input['meta_title'] ?? ''))), 0, 255, 'UTF-8');
        $metaDesc = trim(strip_tags((string) ($input['meta_description'] ?? '')));
        $metaKeywords = mb_substr(trim(strip_tags((string) ($input['meta_keywords'] ?? ''))), 0, 255, 'UTF-8');
        $focusKeyword = mb_substr(trim(strip_tags((string) ($input['focus_keyword'] ?? ''))), 0, 255, 'UTF-8');

        $catRaw = $input['categories'] ?? ($input['category_ids'] ?? ($input['category'] ?? null));
        $catResolved = agent_endpoint_resolve_categories($pdo, $catRaw);
        if (!empty($catResolved['unmatched'])) {
            $warnings[] = 'Một số chuyên mục không khớp nên được bỏ qua: ' . implode(', ', $catResolved['unmatched']);
        }

        $tagsInput = $input['tags'] ?? '';
        $tagsCsv = is_array($tagsInput) ? implode(', ', array_map('strval', $tagsInput)) : (string) $tagsInput;

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "INSERT INTO posts
                    (title, slug, summary, content, status, schema_type, thumbnail, thumbnail_alt, author_name,
                     meta_title, meta_description, meta_keywords, focus_keyword, sidebar_mode, sidebar_position,
                     ai_import_token, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
            );
            $stmt->execute([
                $title, $slug, $summary, $content, $statusInfo['status'], $schemaType,
                $thumbnail, $thumbnailAlt, $authorName,
                $metaTitle, $metaDesc, $metaKeywords, $focusKeyword,
                $sidebarMode, $sidebarPos, $importToken,
            ]);
            $newId = (int) $pdo->lastInsertId();

            $primaryCat = blog_sync_post_categories($pdo, $newId, $catResolved['ids']);
            if (!empty($input['primary_category_id']) && in_array((int) $input['primary_category_id'], $catResolved['ids'], true)) {
                $primaryCat = (int) $input['primary_category_id'];
            }
            if ($primaryCat) {
                $pdo->prepare("UPDATE posts SET primary_category_id = ? WHERE id = ?")->execute([$primaryCat, $newId]);
            }
            if (trim($tagsCsv) !== '') {
                blog_sync_post_tags($pdo, $newId, $tagsCsv);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('agent post_create failed: ' . $e->getMessage());
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'db_error',
                'message' => 'Không thể lưu bài viết vào cơ sở dữ liệu.',
            ], 500, $ctx);
        }

        // Ghi vào audit_logs chung của Admin để quản trị viên nắm bắt.
        try {
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, username, action, resource_type, resource_id, details, ip_address, user_agent)
                 VALUES (?, ?, 'agent_create_post', 'post', ?, ?, ?, ?)"
            )->execute([
                $ownerId,
                'Agent: ' . $keyRow['name'],
                $newId,
                'Tạo bài viết qua Agent API: ' . $title,
                $ctx['ip'],
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255, 'UTF-8'),
            ]);
        } catch (Throwable $e) {
        }

        if (class_exists('PageCache')) {
            try {
                PageCache::invalidateContent('post', $newId, $slug);
            } catch (Throwable $e) {
            }
        }

        $stRow = $pdo->prepare("SELECT * FROM posts WHERE id = ? LIMIT 1");
        $stRow->execute([$newId]);
        $createdRow = $stRow->fetch(PDO::FETCH_ASSOC) ?: ['id' => $newId, 'title' => $title, 'slug' => $slug, 'status' => $statusInfo['status']];

        $ctx['resource_type'] = 'post';
        $ctx['resource_id'] = $newId;
        $resp = [
            'success'      => true,
            'message'      => 'Tạo bài viết thành công.',
            'forced_draft' => $statusInfo['forced_draft'],
            'post'         => agent_endpoint_format_post($pdo, $createdRow, false),
        ];
        if (!empty($warnings)) {
            $resp['warnings'] = $warnings;
        }
        agent_endpoint_respond($pdo, $resp, 201, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 9. UPDATE POST (Partial update an toàn)
     * ---------------------------------------------------------------------- */
    case 'post_update':
        agent_endpoint_require_post_method($pdo, $ctx, ['POST', 'PUT', 'PATCH']);
        agent_endpoint_require_scope($pdo, 'post:update', $ctx);

        $id = (int) ($input['id'] ?? $input['post_id'] ?? 0);
        $findSlug = trim((string) ($input['find_slug'] ?? ''), '/');
        if ($id <= 0 && $findSlug === '' && !empty($input['slug']) && empty($input['new_slug'])) {
            // Nếu chỉ truyền slug mà không truyền id -> tìm theo slug hiện tại.
            $findSlug = trim((string) $input['slug'], '/');
        }

        if ($id > 0) {
            $st = $pdo->prepare("SELECT * FROM posts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $st->execute([$id]);
        } elseif ($findSlug !== '') {
            $st = $pdo->prepare("SELECT * FROM posts WHERE slug = ? AND deleted_at IS NULL LIMIT 1");
            $st->execute([$findSlug]);
        } else {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_input',
                'message' => 'Vui lòng truyền "id" (hoặc "find_slug") của bài viết cần cập nhật.',
            ], 400, $ctx);
        }

        $existing = $st->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'not_found',
                'message' => 'Không tìm thấy bài viết cần cập nhật.',
            ], 404, $ctx);
        }

        $id = (int) $existing['id'];
        $oldSlug = (string) $existing['slug'];
        $warnings = [];

        $title = array_key_exists('title', $input)
            ? mb_substr(trim(strip_tags((string) $input['title'])), 0, 255, 'UTF-8')
            : (string) $existing['title'];
        if ($title === '') {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_input',
                'message' => 'Tiêu đề bài viết không được để trống.',
            ], 400, $ctx);
        }

        // Slug mới chỉ đổi khi truyền new_slug, hoặc khi truyền cả id lẫn slug mới.
        $slug = $oldSlug;
        $requestedSlug = null;
        if (!empty($input['new_slug'])) {
            $requestedSlug = (string) $input['new_slug'];
        } elseif ((int) ($input['id'] ?? $input['post_id'] ?? 0) > 0 && array_key_exists('slug', $input) && trim((string) $input['slug']) !== '') {
            $requestedSlug = (string) $input['slug'];
        }
        if ($requestedSlug !== null) {
            $cand = mb_substr(create_slug($requestedSlug), 0, 220, 'UTF-8');
            if ($cand !== '' && $cand !== $oldSlug) {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE slug = ? AND id <> ?");
                $chk->execute([$cand, $id]);
                $slug = ((int) $chk->fetchColumn() > 0)
                    ? ($cand . '-' . substr(bin2hex(random_bytes(3)), 0, 5))
                    : $cand;
            }
        }

        $canMedia = agent_api_key_has_scope($keyRow, 'media');
        if (array_key_exists('content', $input)) {
            $rawContent = (string) $input['content'];
            if (trim($rawContent) === '') {
                agent_endpoint_respond($pdo, [
                    'success' => false,
                    'error'   => 'invalid_input',
                    'message' => 'Nội dung bài viết không được để trống.',
                ], 400, $ctx);
            }
            $content = agent_api_prepare_content($rawContent, (string) ($input['content_format'] ?? 'auto'));
            $localizeImages = !array_key_exists('localize_images', $input)
                ? $canMedia
                : !in_array($input['localize_images'], [false, 0, '0', 'false'], true);
            if ($localizeImages && $canMedia) {
                $content = agent_endpoint_localize_content_images($pdo, $content, $ownerId, $slug, $warnings);
            }
        } else {
            $content = (string) $existing['content'];
        }

        $summary = array_key_exists('summary', $input)
            ? trim(strip_tags((string) $input['summary']))
            : (array_key_exists('excerpt', $input) ? trim(strip_tags((string) $input['excerpt'])) : (string) ($existing['summary'] ?? ''));

        $statusInfo = array_key_exists('status', $input)
            ? agent_endpoint_resolve_status($input['status'], $keyRow, $apiSettings, (int) $existing['status'])
            : agent_endpoint_resolve_status((int) $existing['status'], $keyRow, $apiSettings, (int) $existing['status']);
        if ($statusInfo['forced_draft']) {
            $warnings[] = 'Chính sách bảo mật chuyển bài viết về trạng thái Nháp (draft).';
        }

        $schemaType = (isset($input['schema_type']) && in_array($input['schema_type'], ['Article', 'BlogPosting', 'NewsArticle'], true))
            ? (string) $input['schema_type']
            : (string) ($existing['schema_type'] ?: 'BlogPosting');
        $sidebarMode = (isset($input['sidebar_mode']) && in_array($input['sidebar_mode'], ['default', 'show', 'hide'], true))
            ? (string) $input['sidebar_mode']
            : (string) ($existing['sidebar_mode'] ?: 'default');
        $sidebarPos = (isset($input['sidebar_position']) && in_array($input['sidebar_position'], ['default', 'left', 'right'], true))
            ? (string) $input['sidebar_position']
            : (string) ($existing['sidebar_position'] ?: 'default');
        $authorName = array_key_exists('author_name', $input)
            ? mb_substr(trim(strip_tags((string) $input['author_name'])), 0, 150, 'UTF-8')
            : (string) ($existing['author_name'] ?? '');

        $thumbErr = null;
        $resolvedThumb = agent_endpoint_resolve_thumbnail($pdo, $input, $ownerId, $canMedia, $slug, $thumbErr);
        if ($thumbErr !== null) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_thumbnail',
                'message' => $thumbErr,
            ], 400, $ctx);
        }
        $thumbnail = $resolvedThumb !== null ? $resolvedThumb : (string) ($existing['thumbnail'] ?? '');
        $thumbnailAlt = array_key_exists('thumbnail_alt', $input)
            ? mb_substr(trim(strip_tags((string) $input['thumbnail_alt'])), 0, 255, 'UTF-8')
            : (string) ($existing['thumbnail_alt'] ?? '');

        $metaTitle = array_key_exists('meta_title', $input)
            ? mb_substr(trim(strip_tags((string) $input['meta_title'])), 0, 255, 'UTF-8')
            : (string) ($existing['meta_title'] ?? '');
        $metaDesc = array_key_exists('meta_description', $input)
            ? trim(strip_tags((string) $input['meta_description']))
            : (string) ($existing['meta_description'] ?? '');
        $metaKeywords = array_key_exists('meta_keywords', $input)
            ? mb_substr(trim(strip_tags((string) $input['meta_keywords'])), 0, 255, 'UTF-8')
            : (string) ($existing['meta_keywords'] ?? '');
        $focusKeyword = array_key_exists('focus_keyword', $input)
            ? mb_substr(trim(strip_tags((string) $input['focus_keyword'])), 0, 255, 'UTF-8')
            : (string) ($existing['focus_keyword'] ?? '');

        $hasCatInput = array_key_exists('categories', $input) || array_key_exists('category_ids', $input) || array_key_exists('category', $input);
        $catResolved = ['ids' => [], 'unmatched' => []];
        if ($hasCatInput) {
            $catRaw = $input['categories'] ?? ($input['category_ids'] ?? ($input['category'] ?? null));
            $catResolved = agent_endpoint_resolve_categories($pdo, $catRaw);
            if (!empty($catResolved['unmatched'])) {
                $warnings[] = 'Chuyên mục không khớp: ' . implode(', ', $catResolved['unmatched']);
            }
        }

        $hasTagsInput = array_key_exists('tags', $input);
        $tagsCsv = '';
        if ($hasTagsInput) {
            $tagsCsv = is_array($input['tags']) ? implode(', ', array_map('strval', $input['tags'])) : (string) $input['tags'];
        }

        try {
            $pdo->beginTransaction();
            $pdo->prepare(
                "UPDATE posts
                 SET title = ?, slug = ?, summary = ?, content = ?, status = ?, schema_type = ?,
                     thumbnail = ?, thumbnail_alt = ?, author_name = ?,
                     meta_title = ?, meta_description = ?, meta_keywords = ?, focus_keyword = ?,
                     sidebar_mode = ?, sidebar_position = ?, updated_at = NOW()
                 WHERE id = ?"
            )->execute([
                $title, $slug, $summary, $content, $statusInfo['status'], $schemaType,
                $thumbnail, $thumbnailAlt, $authorName,
                $metaTitle, $metaDesc, $metaKeywords, $focusKeyword,
                $sidebarMode, $sidebarPos, $id,
            ]);

            if ($hasCatInput) {
                $primaryCat = blog_sync_post_categories($pdo, $id, $catResolved['ids']);
                if (!empty($input['primary_category_id']) && in_array((int) $input['primary_category_id'], $catResolved['ids'], true)) {
                    $primaryCat = (int) $input['primary_category_id'];
                }
                $pdo->prepare("UPDATE posts SET primary_category_id = ? WHERE id = ?")->execute([$primaryCat, $id]);
            }
            if ($hasTagsInput) {
                blog_sync_post_tags($pdo, $id, $tagsCsv);
            }
            if ($slug !== $oldSlug) {
                blog_record_slug_redirect($pdo, $oldSlug, $slug, $id);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('agent post_update failed: ' . $e->getMessage());
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'db_error',
                'message' => 'Lỗi cơ sở dữ liệu khi cập nhật bài viết.',
            ], 500, $ctx);
        }

        try {
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, username, action, resource_type, resource_id, details, ip_address, user_agent)
                 VALUES (?, ?, 'agent_update_post', 'post', ?, ?, ?, ?)"
            )->execute([
                $ownerId,
                'Agent: ' . $keyRow['name'],
                $id,
                'Cập nhật bài viết qua Agent API: ' . $title,
                $ctx['ip'],
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255, 'UTF-8'),
            ]);
        } catch (Throwable $e) {
        }

        if (class_exists('PageCache')) {
            try {
                PageCache::invalidateContent('post', $id, $slug);
                if ($oldSlug !== $slug) {
                    PageCache::invalidateContent('post', $id, $oldSlug);
                }
            } catch (Throwable $e) {
            }
        }

        $stRow = $pdo->prepare("SELECT * FROM posts WHERE id = ? LIMIT 1");
        $stRow->execute([$id]);
        $updatedRow = $stRow->fetch(PDO::FETCH_ASSOC) ?: $existing;

        $ctx['resource_type'] = 'post';
        $ctx['resource_id'] = $id;
        $resp = [
            'success'      => true,
            'message'      => 'Cập nhật bài viết thành công.',
            'forced_draft' => $statusInfo['forced_draft'],
            'post'         => agent_endpoint_format_post($pdo, $updatedRow, false),
        ];
        if (!empty($warnings)) {
            $resp['warnings'] = $warnings;
        }
        agent_endpoint_respond($pdo, $resp, 200, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 10. ENQUEUE INTERNAL AI WRITE JOB (Nhờ hệ thống AI trên web tự viết bài)
     * ---------------------------------------------------------------------- */
    case 'ai_write_enqueue':
        agent_endpoint_require_post_method($pdo, $ctx, ['POST']);
        agent_endpoint_require_scope($pdo, 'ai', $ctx);
        agent_endpoint_require_scope($pdo, 'post:create', $ctx);

        require_once __DIR__ . '/../includes/llm.php';
        require_once __DIR__ . '/../includes/ai-jobs.php';
        require_once __DIR__ . '/../includes/ai-write.php';
        require_once __DIR__ . '/../includes/ai-endpoint.php';

        if (!ai_jobs_schema_ready($pdo)) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'ai_queue_not_ready',
                'message' => 'Hàng đợi AI trên website chưa chạy migration (scripts/migrate_ai_jobs.php).',
            ], 503, $ctx);
        }
        if (!llm_feature_available('write')) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'ai_write_not_configured',
                'message' => 'Website chưa cấu hình model Viết bài trong Admin > Cấu hình AI.',
            ], 503, $ctx);
        }

        $topic = trim(strip_tags((string) ($input['topic'] ?? $input['title'] ?? '')));
        if ($topic === '') {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_input',
                'message' => 'Vui lòng truyền "topic" (chủ đề hoặc tiêu đề bài cần AI viết).',
            ], 400, $ctx);
        }
        $topic = mb_substr($topic, 0, 500, 'UTF-8');
        $brief = mb_substr(trim(strip_tags((string) ($input['brief'] ?? $input['description'] ?? ''))), 0, 2000, 'UTF-8');

        $targetWords = max(400, min(3000, (int) ($input['target_words'] ?? get_setting('ai_write_default_words', '1200'))));
        $imageCount = max(0, min(3, (int) ($input['image_count'] ?? get_setting('ai_write_default_images', '1'))));
        $withThumb = array_key_exists('with_thumb', $input)
            ? !in_array($input['with_thumb'], [false, 0, '0', 'false'], true)
            : ((string) get_setting('ai_write_default_thumb', '1') !== '0');

        $defaultAiStatus = (int) get_setting('ai_write_default_status', '0');
        $statusInfo = agent_endpoint_resolve_status($input['status'] ?? $defaultAiStatus, $keyRow, $apiSettings, $defaultAiStatus);

        $categoryId = (int) get_setting('ai_write_default_category', '0');
        if (isset($input['category']) || isset($input['category_id'])) {
            $catRes = agent_endpoint_resolve_categories($pdo, $input['category'] ?? $input['category_id']);
            if (!empty($catRes['ids'])) {
                $categoryId = (int) $catRes['ids'][0];
            }
        }

        $defaultKeyAuthor = trim((string) ($keyRow['default_author'] ?? '')) ?: $apiSettings['default_author'];
        $authorName = mb_substr(trim(strip_tags((string) ($input['author_name'] ?? $defaultKeyAuthor))), 0, 150, 'UTF-8') ?: $defaultKeyAuthor;

        $reqKey = trim((string) ($input['request_key'] ?? $input['idempotency_key'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $reqKey)) {
            $reqKey = 'agw_' . bin2hex(random_bytes(14));
        }

        $specs = [[
            'request_key' => $reqKey,
            'kind'        => 'write',
            'action'      => 'all',
            'entity_id'   => null,
            'payload'     => [
                'save'         => true,
                'topic'        => $topic,
                'brief'        => $brief,
                'idea_id'      => null,
                'target_words' => $targetWords,
                'image_count'  => $imageCount,
                'with_thumb'   => $withThumb,
                'status'       => $statusInfo['status'],
                'category_id'  => $categoryId,
                'author_name'  => $authorName,
            ],
            'active_key'  => 'write:' . $ownerId . ':' . hash('sha256', 'agent-topic:' . $topic),
        ]];

        try {
            $enq = ai_jobs_enqueue_many($pdo, $ownerId, $specs);
            $kicked = ai_jobs_kick_worker();
        } catch (RuntimeException $e) {
            $code = $e->getMessage() === 'conflict' ? 'conflict' : 'queue_error';
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => $code,
                'message' => $code === 'conflict'
                    ? 'Chủ đề này đang có một tiến trình AI xử lý, vui lòng chờ hoàn tất.'
                    : 'Không thể xếp hàng tác vụ AI lúc này.',
            ], $code === 'conflict' ? 409 : 500, $ctx);
        } catch (Throwable $e) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'queue_error',
                'message' => 'Lỗi khi đưa tác vụ vào hàng đợi AI.',
            ], 500, $ctx);
        }

        $jobId = (int) ($enq['job_ids'][0] ?? 0);
        $ctx['resource_type'] = 'ai_job';
        $ctx['resource_id'] = $jobId;
        agent_endpoint_respond($pdo, [
            'success'      => true,
            'queued'       => true,
            'message'      => 'Đã đưa yêu cầu viết bài AI vào hàng đợi xử lý nền.',
            'job_id'       => $jobId,
            'batch_id'     => (string) ($enq['batch_id'] ?? ''),
            'kicked'       => $kicked,
            'forced_draft' => $statusInfo['forced_draft'],
            'status_url'   => BASE_URL . 'api/agent.php?action=ai_job_status&job_id=' . $jobId,
        ], 202, $ctx);
        break;

    /* ------------------------------------------------------------------------
     * 11. CHECK AI JOB STATUS
     * ---------------------------------------------------------------------- */
    case 'ai_job_status':
        agent_endpoint_require_scope($pdo, 'read', $ctx);
        require_once __DIR__ . '/../includes/ai-jobs.php';

        $jobId = (int) ($input['job_id'] ?? $input['id'] ?? 0);
        if ($jobId <= 0) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'invalid_input',
                'message' => 'Vui lòng truyền "job_id".',
            ], 400, $ctx);
        }

        $row = ai_jobs_load_owned($pdo, $ownerId, $jobId);
        if (!$row) {
            agent_endpoint_respond($pdo, [
                'success' => false,
                'error'   => 'not_found',
                'message' => 'Không tìm thấy job AI.',
            ], 404, $ctx);
        }

        $formatted = ai_jobs_row($row, true);
        $postData = null;
        if (!empty($formatted['entity_id'])) {
            $stPost = $pdo->prepare("SELECT * FROM posts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            $stPost->execute([(int) $formatted['entity_id']]);
            $pRow = $stPost->fetch(PDO::FETCH_ASSOC);
            if ($pRow) {
                $postData = agent_endpoint_format_post($pdo, $pRow, false);
            }
        }

        $ctx['resource_type'] = 'ai_job';
        $ctx['resource_id'] = $jobId;
        agent_endpoint_respond($pdo, [
            'success' => true,
            'job'     => $formatted,
            'post'    => $postData,
        ], 200, $ctx);
        break;

    default:
        agent_endpoint_respond($pdo, [
            'success'           => false,
            'error'             => 'unknown_action',
            'message'           => 'Action "' . $action . '" không tồn tại. Gọi GET ?action=ping để xem danh sách actions hỗ trợ.',
            'supported_actions' => [
                'ping', 'openapi', 'categories', 'tags', 'posts', 'post_get',
                'media_upload', 'ai_generate_image', 'post_create', 'post_update',
                'ai_write_enqueue', 'ai_job_status',
            ],
        ], 400, $ctx);
}
