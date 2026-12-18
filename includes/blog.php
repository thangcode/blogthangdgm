<?php
/**
 * includes/blog.php — Helper dùng chung cho blog (bài viết, category, tag, TOC).
 * Tái dùng get_image_url, postUrl, categoryUrl, tagUrl.
 */

/**
 * Lấy danh sách category của 1 bài (kèm primary lên đầu).
 */
function blog_post_categories(PDO $pdo, int $postId): array
{
    try {
        $stmt = $pdo->prepare(
            "SELECT c.id, c.name, c.slug FROM post_categories pc
             JOIN categories c ON c.id = pc.category_id
             WHERE pc.post_id = ? ORDER BY c.name ASC"
        );
        $stmt->execute([$postId]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Lấy category chính của bài (primary_category_id, fallback category đầu tiên).
 */
function blog_primary_category(PDO $pdo, array $post): ?array
{
    $pid = (int) ($post['primary_category_id'] ?? 0);
    try {
        if ($pid > 0) {
            $s = $pdo->prepare("SELECT id, name, slug FROM categories WHERE id = ? LIMIT 1");
            $s->execute([$pid]);
            $row = $s->fetch();
            if ($row) return $row;
        }
        $cats = blog_post_categories($pdo, (int) $post['id']);
        return $cats[0] ?? null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Lấy tag của 1 bài.
 */
function blog_post_tags(PDO $pdo, int $postId): array
{
    try {
        $stmt = $pdo->prepare(
            "SELECT t.id, t.name, t.slug FROM post_tags pt
             JOIN tags t ON t.id = pt.tag_id
             WHERE pt.post_id = ? ORDER BY t.name ASC"
        );
        $stmt->execute([$postId]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Bài liên quan: cùng category chính, loại trừ bài hiện tại.
 */
function blog_related_posts(PDO $pdo, array $post, int $limit = 3): array
{
    $cat = blog_primary_category($pdo, $post);
    if (!$cat) return [];
    try {
        $stmt = $pdo->prepare(
            "SELECT DISTINCT p.id, p.title, p.slug, p.thumbnail, p.created_at
             FROM posts p JOIN post_categories pc ON pc.post_id = p.id
             WHERE pc.category_id = ? AND p.id <> ? AND p.status = 1 AND p.deleted_at IS NULL
             ORDER BY p.created_at DESC LIMIT " . (int) $limit
        );
        $stmt->execute([(int) $cat['id'], (int) $post['id']]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Sinh mục lục (TOC) từ heading h2/h3 trong HTML; gắn id cho heading.
 * Trả về [tocHtml, contentHtmlWithAnchors].
 */
function blog_build_toc(string $html): array
{
    if (trim($html) === '' || !preg_match_all('/<h([23])\b[^>]*>(.*?)<\/h\1>/is', $html, $m, PREG_SET_ORDER)) {
        return ['', $html];
    }
    $items = [];
    $used = [];
    foreach ($m as $mt) {
        $level = (int) $mt[1];
        $text = trim(html_entity_decode(strip_tags($mt[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($text === '') continue;
        $base = function_exists('create_slug') ? create_slug($text) : preg_replace('/[^a-z0-9]+/', '-', strtolower($text));
        if ($base === '') $base = 'muc';
        $id = $base;
        $i = 2;
        while (isset($used[$id])) { $id = $base . '-' . $i; $i++; }

        // Gắn id vào heading đầu tiên khớp (chưa có id)
        $orig = $mt[0];
        if (preg_match('/\sid=["\']([^"\']+)["\']/i', $orig, $id_match) && trim($id_match[1]) !== '') {
            $decodedId = trim(html_entity_decode($id_match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $safeId = preg_replace('/[^A-Za-z0-9._:-]+/', '-', $decodedId);
            $safeId = trim((string) $safeId, '-');
            if ($safeId !== '') {
                $id = $safeId;
            }
            if ($id !== $id_match[1]) {
                $new = preg_replace('/\sid=["\'][^"\']*["\']/i', ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"', $orig, 1);
                $pos = strpos($html, $orig);
                if ($pos !== false) {
                    $html = substr_replace($html, $new, $pos, strlen($orig));
                }
            }
        } else {
            $new = preg_replace('/<h' . $level . '\b/i', '<h' . $level . ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"', $orig, 1);
            $pos = strpos($html, $orig);
            if ($pos !== false) {
                $html = substr_replace($html, $new, $pos, strlen($orig));
            }
        }
        $used[$id] = true;
        $items[] = ['level' => $level, 'text' => $text, 'id' => $id];
    }
    if (count($items) < 3) {
        return ['', $html]; // bài ngắn -> không cần TOC
    }
    $toc = '<nav class="blog-toc" aria-labelledby="blogTocTitle"><details class="blog-toc__details"><summary class="blog-toc__title" id="blogTocTitle"><span><i class="bi bi-list-ul"></i> Mục lục</span><span class="blog-toc__toggle" aria-hidden="true"></span></summary><ol>';
    foreach ($items as $it) {
        $cls = $it['level'] === 3 ? ' class="toc-sub"' : '';
        $toc .= '<li' . $cls . '><a href="#' . htmlspecialchars((string) $it['id'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($it['text'], ENT_QUOTES, 'UTF-8') . '</a></li>';
    }
    $toc .= '</ol></details></nav>';
    return [$toc, $html];
}

/**
 * Bọc bảng trong .table-responsive (giữ layout mobile).
 */
function blog_wrap_tables(string $html): string
{
    if ($html === '') return $html;
    $html = preg_replace('/<table\b([^>]*)>/i', '<div class="table-responsive"><table$1>', $html);
    $html = preg_replace('/<\/table>/i', '</table></div>', $html);
    return $html;
}

/**
 * Trích video ID từ URL YouTube (youtu.be, watch?v=, embed, shorts). Null nếu không phải.
 */
function blog_normalize_wp_content(string $html): string
{
    if ($html === '') return $html;

    $html = preg_replace_callback('~\[caption\b([^\]]*)\](.*?)\[/caption\]~is', function ($m) {
        $attrs = (string) $m[1];
        $inner = (string) $m[2];

        if (!preg_match('~<img\b[^>]*>~i', $inner, $imgMatch)) {
            return trim(strip_tags($inner));
        }

        $img = $imgMatch[0];
        $captionHtml = trim(str_replace($img, '', $inner));
        $captionText = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($captionHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $class = 'wp-caption';
        if (preg_match('/\balign="([^"]+)"/i', $attrs, $align)) {
            $class .= ' ' . preg_replace('/[^a-z0-9_-]/i', '', $align[1]);
        }

        $style = '';
        if (preg_match('/\bwidth="(\d+)"/i', $attrs, $width)) {
            $style = ' style="max-width:' . (int) $width[1] . 'px"';
        }

        $figure = '<figure class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' . $style . '>' . $img;
        if ($captionText !== '') {
            $figure .= '<figcaption>' . htmlspecialchars($captionText, ENT_QUOTES, 'UTF-8') . '</figcaption>';
        }
        return $figure . '</figure>';
    }, $html);

    $html = preg_replace('~\[/?caption[^\]]*\]~i', '', $html);

    // Tối ưu LCP và CLS: 
    // - Ảnh đầu tiên: gỡ lazy, thêm fetchpriority="high"
    // - Mọi ảnh: thêm width, height nếu thiếu (giảm CLS)
    $html = preg_replace_callback('/<img\b[^>]*>/i', function($m) {
        static $first_img_found = false;
        $img = $m[0];

        // 1. Thêm width/height nếu thiếu
        if (!preg_match('/\bwidth=["\']\d+["\']/', $img) && preg_match('/src=["\']([^"\']+)["\']/', $img, $src_match)) {
            $src = $src_match[1];
            // Chỉ lấy kích thước nếu là ảnh local
            if (strpos($src, BASE_URL) === 0 || strpos($src, '/') === 0 || !preg_match('#^https?://#i', $src)) {
                $path_part = parse_url($src, PHP_URL_PATH);
                $local_path = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . $path_part;
                if (file_exists($local_path)) {
                    $size = @getimagesize($local_path);
                    if ($size) {
                        $img = str_replace('<img', '<img width="' . $size[0] . '" height="' . $size[1] . '"', $img);
                    }
                }
            }
        }

        // 2. Xử lý LCP / Lazy-load
        if (!$first_img_found) {
            $first_img_found = true;
            $img = preg_replace('/\bloading=["\']lazy["\']/i', '', $img);
            if (stripos($img, 'fetchpriority') === false) {
                $img = str_replace('<img', '<img fetchpriority="high"', $img);
            }
        } else {
            if (stripos($img, 'loading=') === false) {
                $img = str_replace('<img', '<img loading="lazy" decoding="async"', $img);
            }
        }

        return $img;
    }, $html);

    return $html;
}

function blog_clean_wp_text(string $text): string
{
    $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('~\[caption\b[^\]]*\].*?\[/caption\]~is', ' ', $text);
    $text = preg_replace('~\[caption\b.*$~is', ' ', $text);
    $text = preg_replace('~\[[a-zA-Z_][a-zA-Z0-9_-]*(?:\s+[^\]]*)?\]|\[/[a-zA-Z_][a-zA-Z0-9_-]*\]~', ' ', $text);
    $text = strip_tags($text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim((string) $text);
}

function blog_youtube_id(string $url): ?string
{
    $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $patterns = [
        '~youtu\.be/([A-Za-z0-9_-]{11})~i',
        '~youtube\.com/watch\?(?:[^"\s]*&)?v=([A-Za-z0-9_-]{11})~i',
        '~youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{11})~i',
        '~youtube\.com/shorts/([A-Za-z0-9_-]{11})~i',
    ];
    foreach ($patterns as $re) {
        if (preg_match($re, $url, $m)) return $m[1];
    }
    return null;
}

/**
 * HTML iframe nhúng YouTube responsive (16:9, lazy, no-cookie domain).
 */
function blog_youtube_iframe(string $id): string
{
    $id = htmlspecialchars($id, ENT_QUOTES, 'UTF-8');
    return '<div class="video-embed"><iframe src="https://www.youtube-nocookie.com/embed/' . $id . '"'
        . ' title="YouTube video" loading="lazy" frameborder="0"'
        . ' allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"'
        . ' allowfullscreen></iframe></div>';
}

/**
 * Nhúng / chuẩn hoá video YouTube trong nội dung bài (giống oEmbed WordPress):
 *  - <iframe> YouTube thô (từ WordPress, height cố định) -> bọc khung responsive.
 *  - URL trần trọn trong 1 thẻ <p> -> thay bằng iframe.
 *  - URL trần đứng riêng 1 dòng -> thay bằng iframe.
 * KHÔNG đụng URL nằm trong <a href> hay xen giữa văn bản, KHÔNG bọc lại iframe đã trong .video-embed.
 */
/**
 * Hạ cấp mọi thẻ <h1> trong NỘI DUNG bài/trang xuống <h2>.
 * Tránh trùng H1 với tiêu đề trang (mỗi trang chỉ nên có đúng 1 H1 — chuẩn SEO).
 */
function blog_demote_headings(string $html): string
{
    if ($html === '' || stripos($html, '<h1') === false) return $html;
    return preg_replace('~<(/?)h1(\b[^>]*)>~i', '<$1h2$2>', $html);
}

/**
 * Trích YouTube video id ĐẦU TIÊN trong nội dung HTML (dùng cho VideoObject schema).
 */
function blog_extract_youtube_id(string $html): ?string
{
    if ($html === '' || stripos($html, 'youtu') === false) return null;
    if (preg_match('~(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:[^"\s]*&)?v=|embed/|shorts/))([A-Za-z0-9_-]{11})~i', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $m)) {
        return $m[1];
    }
    return null;
}

function blog_embed_youtube(string $html): string
{
    if ($html === '' || stripos($html, 'youtu') === false) return $html;

    // 0) <iframe> YouTube thô -> rút id, dựng lại trong khung .video-embed responsive.
    if (stripos($html, '<iframe') !== false) {
        $html = preg_replace_callback(
            '~<iframe\b[^>]*\bsrc=("|\')([^"\']*youtu[^"\']*)\1[^>]*>\s*</iframe>~i',
            function ($m) {
                $id = blog_youtube_id($m[2]);
                return $id ? blog_youtube_iframe($id) : $m[0];
            },
            $html
        );
        // Dọn khung .video-embed lồng nhau nếu iframe vốn đã được bọc sẵn.
        $html = preg_replace(
            '~<div class="video-embed">\s*(<div class="video-embed">.*?</div>)\s*</div>~is',
            '$1',
            $html
        );
    }

    // 1) Khối đơn (<p>, <div>, <h1..h6>) chỉ chứa đúng 1 URL YouTube trần
    //    HOẶC 1 thẻ <a href="URL">URL</a> do TinyMCE autolink tự bọc khi dán link.
    $html = preg_replace_callback(
        '~<(p|div|h[1-6])\b[^>]*>(?:\s|&nbsp;|<br\s*/?>|<(?:/?(?:strong|b|em|i|span))\b[^>]*>)*(?:<a\b[^>]*\bhref=("|\')([^"\']*youtu[^"\']*)\2[^>]*>([\s\S]*?)</a>|((?:https?:)?//[^\s<]*youtu[^\s<]*))(?:\s|&nbsp;|<br\s*/?>|<(?:/?(?:strong|b|em|i|span))\b[^>]*>)*</\1>~iu',
        function ($m) {
            if (!empty($m[5])) {
                $id = blog_youtube_id($m[5]);
                return $id ? blog_youtube_iframe($id) : $m[0];
            }
            $hrefUrl = (string) ($m[3] ?? '');
            $anchorText = trim(str_replace("\xC2\xA0", ' ', html_entity_decode(strip_tags((string) ($m[4] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $idHref = blog_youtube_id($hrefUrl);
            $idText = blog_youtube_id($anchorText);
            // Chỉ tự nhúng khi nội dung chữ của thẻ <a> cũng chính là URL YouTube (tránh biến tiêu đề có gắn link thành iframe)
            if ($idHref && $idText && $idHref === $idText && !preg_match('/\s/u', $anchorText)) {
                return blog_youtube_iframe($idHref);
            }
            return $m[0];
        },
        $html
    );

    // 2) URL trần hoặc <a href="URL">URL</a> đứng riêng 1 dòng (ngăn cách bởi \n hoặc <br>).
    $html = preg_replace_callback(
        '~(^|\n|<br\s*/?>)(?:\s|&nbsp;)*(?:<a\b[^>]*\bhref=("|\')([^"\']*youtu[^"\']*)\2[^>]*>\s*((?:https?:)?//[^\s<]*youtu[^\s<]*)\s*</a>|((?:https?:)?//[^\s<]*youtu[^\s<]*))(?:\s|&nbsp;)*(?=\n|<br\s*/?>|$)~iu',
        function ($m) {
            if (!empty($m[5])) {
                $id = blog_youtube_id($m[5]);
                return $id ? $m[1] . blog_youtube_iframe($id) : $m[0];
            }
            $idHref = blog_youtube_id((string) ($m[3] ?? ''));
            $idText = blog_youtube_id((string) ($m[4] ?? ''));
            if ($idHref && $idText && $idHref === $idText) {
                return $m[1] . blog_youtube_iframe($idHref);
            }
            return $m[0];
        },
        $html
    );

    return $html;
}

/**
 * URL ảnh đại diện bài (fallback placeholder).
 */
function blog_thumb(array $post): string
{
    return get_image_url($post['thumbnail'] ?? '', 'news');
}

/**
 * Render 1 card bài viết (dùng chung ở trang chủ, category, tag, liên quan).
 */
function blog_card(array $p): string
{
    $url = postUrl($p['slug']);
    $thumb_path = (string) ($p['thumbnail'] ?? '');
    $thumb = $thumb_path !== '' ? app_resized_image_url($thumb_path, 360) : blog_thumb($p);
    $srcset = $thumb_path !== '' ? app_image_srcset($thumb_path, [320, 360, 480]) : '';
    $alt = $p['thumbnail_alt'] ?? $p['title'];
    ob_start(); ?>
    <article class="card h-100 border-0 shadow-sm blog-card">
        <a href="<?php echo $url; ?>" class="blog-card__thumb" aria-label="<?php echo e($p['title']); ?>">
            <img src="<?php echo e($thumb); ?>"<?php echo $srcset !== '' ? ' srcset="' . $srcset . '" sizes="(max-width: 575px) 320px, (max-width: 991px) 50vw, 33vw"' : ''; ?> alt="<?php echo e($alt); ?>" width="480" height="270" loading="lazy" decoding="async">
        </a>
        <div class="card-body d-flex flex-column">
            <h3 class="blog-card__title"><a href="<?php echo $url; ?>"><?php echo e($p['title']); ?></a></h3>
            <?php if (!empty($p['summary'])): ?>
                <p class="blog-card__excerpt"><?php echo e(mb_substr(strip_tags($p['summary']), 0, 110, 'UTF-8')); ?>…</p>
            <?php endif; ?>
            <div class="blog-card__meta mt-auto">
                <i class="bi bi-clock"></i>
                <time datetime="<?php echo date('c', strtotime($p['created_at'])); ?>"><?php echo date('d/m/Y', strtotime($p['created_at'])); ?></time>
            </div>
        </div>
    </article>
    <?php return ob_get_clean();
}

/**
 * Đồng bộ category cho bài (mảng id). Trả về primary (id đầu tiên) hoặc null.
 */
function blog_sync_post_categories(PDO $pdo, int $postId, array $catIds): ?int
{
    $catIds = array_values(array_unique(array_filter(array_map('intval', $catIds), fn($v) => $v > 0)));
    $pdo->prepare("DELETE FROM post_categories WHERE post_id = ?")->execute([$postId]);
    $ins = $pdo->prepare("INSERT IGNORE INTO post_categories (post_id, category_id) VALUES (?, ?)");
    foreach ($catIds as $cid) {
        $ins->execute([$postId, $cid]);
    }
    return $catIds[0] ?? null;
}

/**
 * Đồng bộ tag cho bài từ chuỗi CSV tên tag (tự tạo tag mới nếu chưa có).
 */
function blog_sync_post_tags(PDO $pdo, int $postId, string $tagsCsv): void
{
    $names = array_filter(array_map('trim', explode(',', $tagsCsv)), fn($v) => $v !== '');
    if ($pdo->inTransaction()) {
        $lock = $pdo->prepare('SELECT id FROM posts WHERE id=? LIMIT 1 FOR UPDATE');
        $lock->execute([$postId]);
        if (!$lock->fetchColumn()) return;
        $pdo->prepare('SELECT tag_id FROM post_tags WHERE post_id=? FOR UPDATE')->execute([$postId]);
    }
    $pdo->prepare("DELETE FROM post_tags WHERE post_id = ?")->execute([$postId]);
    if (empty($names)) return;
    $ins = $pdo->prepare("INSERT IGNORE INTO post_tags (post_id, tag_id) VALUES (?, ?)");
    foreach ($names as $name) {
        $slug = create_slug($name);
        if ($slug === '') continue;
        $sel = $pdo->prepare("SELECT id FROM tags WHERE slug = ? LIMIT 1");
        $sel->execute([$slug]);
        $tid = $sel->fetchColumn();
        if (!$tid) {
            $pdo->prepare("INSERT INTO tags (name, slug, created_at) VALUES (?, ?, NOW())")->execute([$name, $slug]);
            $tid = (int) $pdo->lastInsertId();
        }
        $ins->execute([$postId, (int) $tid]);
    }
}

/**
 * Tạo bản ghi slug_redirects 301 khi đổi slug bài viết.
 */
function blog_record_slug_redirect(PDO $pdo, string $oldSlug, string $newSlug, int $postId): void
{
    $oldSlug = trim($oldSlug, '/');
    $newSlug = trim($newSlug, '/');
    if ($oldSlug === '' || $oldSlug === $newSlug) return;
    try {
        $pdo->prepare("INSERT INTO slug_redirects (old_path, new_path, entity_type, entity_id, created_at)
                       VALUES (?, ?, 'post', ?, NOW())")
            ->execute(['/' . $oldSlug . '/', '/' . $newSlug . '/', $postId]);
    } catch (Throwable $e) { /* bảng/cột có thể khác — bỏ qua an toàn */ }
}

/**
 * Upload file tài liệu (pdf/doc/docx/xls/xlsx/ppt/pptx/zip).
 * Trả về [path nội bộ, tên gốc] hoặc [null, null] nếu lỗi.
 */
function blog_upload_document(array $file): array
{
    if (!isset($file['error'], $file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return [null, null];
    }
    $maxDocBytes = 25 * 1024 * 1024; // tối đa 25MB
    $size = isset($file['size']) ? (int) $file['size'] : (int) @filesize($file['tmp_name']);
    if ($size <= 0 || $size > $maxDocBytes) {
        return [null, null];
    }
    $allowed = [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
    ];
    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!isset($allowed[$ext])) {
        return [null, null];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = strtolower((string) $finfo->file($file['tmp_name']));
    if (!in_array($detectedMime, $allowed[$ext], true)) {
        return [null, null];
    }
    // Với PDF, kiểm tra thêm chữ ký đầu file %PDF-
    if ($ext === 'pdf') {
        $fh = @fopen($file['tmp_name'], 'rb');
        $head = $fh ? (string) fread($fh, 5) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($head !== '%PDF-') {
            return [null, null];
        }
    }
    $dir = ROOT_PATH . 'assets/uploads/documents/';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = $dir . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents(
            $ht,
            "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
        );
    }
    $idx = $dir . 'index.html';
    if (!is_file($idx)) {
        @file_put_contents($idx, "<!doctype html><title>403</title>");
    }
    $origName = preg_replace('/[^\p{L}\p{N}\.\-_ ]+/u', '', (string) $file['name']);
    $safe = 'doc_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . $safe)) {
        return [null, null];
    }
    return ['assets/uploads/documents/' . $safe, $origName ?: $safe];
}

function blog_ensure_post_ratings_schema(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `post_ratings` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `post_id` INT UNSIGNED NOT NULL,
            `rating` TINYINT UNSIGNED NOT NULL,
            `reviewer_name` VARCHAR(120) NOT NULL DEFAULT '',
            `comment` TEXT NULL,
            `identity_hash` CHAR(64) NOT NULL,
            `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
            `user_agent_hash` CHAR(64) NOT NULL DEFAULT '',
            `status` ENUM('approved','pending','spam') NOT NULL DEFAULT 'approved',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_post_identity` (`post_id`, `identity_hash`),
            KEY `idx_post_status` (`post_id`, `status`),
            KEY `idx_created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `post_rating_legacy` (
            `post_id` INT UNSIGNED NOT NULL,
            `rating_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `rating_sum` DECIMAL(10,2) NOT NULL DEFAULT 0,
            `rating_avg` DECIMAL(4,2) NOT NULL DEFAULT 0,
            `source` VARCHAR(40) NOT NULL DEFAULT 'kk-star-ratings',
            `source_ref` VARCHAR(80) NOT NULL DEFAULT '',
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`post_id`),
            KEY `idx_source_ref` (`source`, `source_ref`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
    }
}

function blog_rating_identity_hash(): string
{
    $ip = function_exists('get_client_ip_address')
        ? get_client_ip_address()
        : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $salt = defined('SECURITY_KEY') ? SECURITY_KEY : (defined('DB_NAME') ? DB_NAME : 'blog');
    return hash('sha256', $ip . '|' . $ua . '|' . $salt);
}

function blog_post_rating_summary(PDO $pdo, int $postId): array
{
    $summary = [
        'count' => 0,
        'average' => 0.0,
        'average_text' => '0.0',
        'percent' => 0,
    ];
    if ($postId <= 0) {
        return $summary;
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT
                COALESCE(l.rating_count, 0) + COALESCE(r.rating_count, 0) AS rating_count,
                COALESCE(l.rating_sum, 0) + COALESCE(r.rating_sum, 0) AS rating_sum
             FROM (SELECT ? AS post_id) p
             LEFT JOIN post_rating_legacy l ON l.post_id = p.post_id
             LEFT JOIN (
                SELECT post_id, COUNT(*) AS rating_count, SUM(rating) AS rating_sum
                FROM post_ratings
                WHERE post_id = ? AND status = 'approved'
                GROUP BY post_id
             ) r ON r.post_id = p.post_id"
        );
        $stmt->execute([$postId, $postId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $count = (int) ($row['rating_count'] ?? 0);
        $sum = (float) ($row['rating_sum'] ?? 0);
        $avg = $count > 0 ? ($sum / $count) : 0.0;
        $summary['count'] = $count;
        $summary['average'] = $avg;
        $summary['average_text'] = number_format($avg, 1, '.', '');
        $summary['percent'] = (int) round(max(0, min(5, $avg)) / 5 * 100);
    } catch (Throwable $e) {
    }

    return $summary;
}

/**
 * Card bài viết dạng DANH SÁCH (ảnh trái, nội dung phải) — dùng cho layout list.
 */
function blog_card_list(array $p): string
{
    $url = postUrl($p['slug']);
    $thumb_path = (string) ($p['thumbnail'] ?? '');
    $thumb = $thumb_path !== '' ? app_resized_image_url($thumb_path, 320) : blog_thumb($p);
    $srcset = $thumb_path !== '' ? app_image_srcset($thumb_path, [200, 240, 320]) : '';
    $alt = $p['thumbnail_alt'] ?? $p['title'];
    ob_start(); ?>
    <article class="blog-card-list">
        <a href="<?php echo $url; ?>" class="blog-card-list__thumb">
            <img src="<?php echo e($thumb); ?>"<?php echo $srcset !== '' ? ' srcset="' . $srcset . '" sizes="(max-width: 480px) calc(100vw - 24px), 200px"' : ''; ?> alt="<?php echo e($alt); ?>" width="320" height="220" loading="lazy" decoding="async">
        </a>
        <div class="blog-card-list__body">
            <h3 class="blog-card-list__title"><a href="<?php echo $url; ?>"><?php echo e($p['title']); ?></a></h3>
            <?php if (!empty($p['summary'])): ?>
                <p class="blog-card-list__excerpt"><?php echo e(mb_substr(strip_tags($p['summary']), 0, 140, 'UTF-8')); ?>…</p>
            <?php endif; ?>
            <div class="blog-card__meta"><i class="bi bi-clock"></i>
                <time datetime="<?php echo date('c', strtotime($p['created_at'])); ?>"><?php echo date('d/m/Y', strtotime($p['created_at'])); ?></time></div>
        </div>
    </article>
    <?php return ob_get_clean();
}

/**
 * Card bài viết dạng PHỦ ẢNH (ảnh nền + chữ overlay) — dùng cho layout overlay/magazine.
 */
function blog_card_overlay(array $p, bool $large = false): string
{
    $url = postUrl($p['slug']);
    $thumb_path = (string) ($p['thumbnail'] ?? '');
    $target_width = $large ? 960 : 480;
    $thumb = $thumb_path !== '' ? app_resized_image_url($thumb_path, $target_width) : blog_thumb($p);
    $srcset = $thumb_path !== '' ? app_image_srcset($thumb_path, $large ? [480, 768, 960] : [320, 360, 480]) : '';
    $alt = $p['thumbnail_alt'] ?? $p['title'];
    $cls = $large ? ' blog-card-overlay--lg' : '';
    ob_start(); ?>
    <a href="<?php echo $url; ?>" class="blog-card-overlay<?php echo $cls; ?>" aria-label="<?php echo e($p['title']); ?>">
        <img src="<?php echo e($thumb); ?>"<?php echo $srcset !== '' ? ' srcset="' . $srcset . '" sizes="' . ($large ? '(max-width: 991px) 100vw, 58vw' : '(max-width: 575px) 100vw, 33vw') . '"' : ''; ?> alt="<?php echo e($alt); ?>" width="<?php echo $target_width; ?>" height="<?php echo (int) round($target_width * 9 / 16); ?>" loading="lazy" decoding="async">
        <span class="blog-card-overlay__grad"></span>
        <span class="blog-card-overlay__body">
            <span class="blog-card-overlay__title"><?php echo e($p['title']); ?></span>
            <span class="blog-card-overlay__meta"><i class="bi bi-clock"></i> <?php echo date('d/m/Y', strtotime($p['created_at'])); ?></span>
        </span>
    </a>
    <?php return ob_get_clean();
}

/**
 * Trả về chuỗi style padding/margin cho 1 block trang chủ.
 * Đọc $GLOBALS['block_spacing'] (mảng pt/pb/mt/mb px) do index.php set theo từng block.
 */
function block_spacing_style(int $defaultPt = 48, int $defaultPb = 48): string
{
    $s = $GLOBALS['block_spacing'] ?? [];
    $num = function ($v, $def) {
        return ($v === '' || $v === null || !is_numeric($v)) ? (int) $def : max(0, min(300, (int) $v));
    };
    $pt = $num($s['pt'] ?? null, $defaultPt);
    $pb = $num($s['pb'] ?? null, $defaultPb);
    $mt = $num($s['mt'] ?? null, 0);
    $mb = $num($s['mb'] ?? null, 0);
    return "padding-top:{$pt}px;padding-bottom:{$pb}px;margin-top:{$mt}px;margin-bottom:{$mb}px;";
}


if (!function_exists('blog_import_remote_image')) {
    /**
     * Tải 1 ảnh từ URL về thư viện media, trả về đường dẫn tương đối (hoặc null nếu lỗi).
     */
    function blog_import_remote_image(PDO $pdo, string $url, string $altName = '', array $opts = []): ?string
    {
        $url = trim($url);
        if ($url === '' || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) return null;
        if (!function_exists('curl_init')) return null;
        $pinnedResolve = null;
        if (function_exists('app_validate_public_outbound_url')) {
            $ssrfCheck = app_validate_public_outbound_url($url, [80, 443]);
            if (empty($ssrfCheck['ok'])) return null;
            if (!empty($ssrfCheck['host']) && !empty($ssrfCheck['ip']) && !filter_var($ssrfCheck['host'], FILTER_VALIDATE_IP)) {
                $ipFmt = strpos($ssrfCheck['ip'], ':') !== false ? '[' . $ssrfCheck['ip'] . ']' : $ssrfCheck['ip'];
                $pinnedResolve = [$ssrfCheck['host'] . ':' . $ssrfCheck['port'] . ':' . $ipFmt];
            }
        }
        $timeout = max(1.0, min(30.0, (float) ($opts['timeout'] ?? 15.0)));
        $deadline = is_numeric($opts['deadline'] ?? null) ? (float) $opts['deadline'] : microtime(true) + $timeout;
        $remaining = min($timeout, $deadline - microtime(true));
        if ($remaining <= 0.1) return null;
        $connectTimeout = max(0.1, min($remaining, (float) ($opts['connect_timeout'] ?? 5.0)));

        $maxBytes = 8 * 1024 * 1024;
        $data = '';
        $tooLarge = false;
        $ch = curl_init($url);
        if ($ch === false) return null;
        $ssl = function_exists('app_curl_ssl_opts')
            ? app_curl_ssl_opts()
            : [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];
        if (($ssl[CURLOPT_SSL_VERIFYPEER] ?? true) === false) {
            $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
            $host = preg_replace('/:\d+$/', '', $host);
            $cwd = str_replace('\\', '/', (string) getcwd());
            $isLocal = PHP_SAPI === 'cli' && stripos(PHP_OS, 'WIN') === 0
                && preg_match('~/(?:xamp|xampp)/htdocs(?:/|$)~i', $cwd) === 1;
            $isLocal = $isLocal || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1'
                || substr($host, -5) === '.test' || substr($host, -6) === '.local';
            if (!$isLocal) {
                $ssl[CURLOPT_SSL_VERIFYPEER] = true;
                $ssl[CURLOPT_SSL_VERIFYHOST] = 2;
                unset($ssl[CURLOPT_CAINFO]);
            }
        }
        curl_setopt_array($ch, $ssl);
        $curlOpts = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_TIMEOUT_MS => max(1, (int) floor($remaining * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) floor($connectTimeout * 1000)),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$data, &$tooLarge, $maxBytes): int {
                if (strlen($data) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $data .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS')) {
            $curlOpts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $curlOpts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($pinnedResolve !== null && defined('CURLOPT_RESOLVE')) {
            $curlOpts[CURLOPT_RESOLVE] = $pinnedResolve;
        }
        curl_setopt_array($ch, $curlOpts);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = strtolower(trim((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)));
        curl_close($ch);
        if ($ok === false || $tooLarge || $code < 200 || $code >= 300 || $data === '') return null;
        if ($contentType !== '' && strpos($contentType, 'image/') !== 0 && $contentType !== 'application/octet-stream') return null;
        $info = @getimagesizefromstring($data);
        if ($info === false || empty($info[0])) return null;
        if (function_exists('app_validate_image_dimensions') && !app_validate_image_dimensions($info[0] ?? 0, $info[1] ?? 0)) return null;
        $mime = $info['mime'] ?? 'image/jpeg';
        $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        if (!isset($extMap[$mime])) return null;
        $ext = $extMap[$mime];
        $root = defined('ROOT_PATH') ? rtrim(ROOT_PATH, '/\\') . '/' : dirname(__DIR__) . '/';
        $ym = date('Y/m');
        $dir = $root . 'assets/uploads/media/' . $ym . '/';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $base = function_exists('create_slug') ? create_slug($altName ?: 'thumb') : 'thumb';
        if ($base === '') $base = 'thumb';
        $stored = date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '-' . substr($base, 0, 40) . '.' . $ext;
        $abs = $dir . $stored;
        if (@file_put_contents($abs, $data) === false) return null;
        if (!function_exists('sanitize_uploaded_image') || !sanitize_uploaded_image($abs, $mime)) {
            @unlink($abs);
            return null;
        }
        $rel = 'assets/uploads/media/' . $ym . '/' . $stored;
        if (function_exists('register_media_file')) @register_media_file($pdo, $abs, $rel, ($altName ?: $stored));
        return $rel;
    }
}

if (!function_exists('blog_import_youtube_thumb')) {
    /**
     * Tải ảnh đại diện từ thumbnail YouTube (ưu tiên maxres, fallback hq). Trả về path tương đối hoặc null.
     */
    function blog_import_youtube_thumb(PDO $pdo, string $videoId, string $altName = '', array $opts = []): ?string
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{11}\z/', $videoId)) return null;
        $timeout = max(1.0, min(45.0, (float) ($opts['timeout'] ?? 20.0)));
        $deadline = is_numeric($opts['deadline'] ?? null) ? (float) $opts['deadline'] : microtime(true) + $timeout;
        foreach (['maxresdefault', 'sddefault', 'hqdefault'] as $q) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.1) break;
            $rel = blog_import_remote_image($pdo, "https://i.ytimg.com/vi/{$videoId}/{$q}.jpg", $altName, array_merge($opts, [
                'deadline' => $deadline,
                'timeout' => $remaining,
            ]));
            if ($rel) return $rel;
        }
        return null;
    }
}

if (!function_exists('blog_document_download_url')) {
    /**
     * Sinh URL tải tài liệu có chữ ký HMAC-SHA256 và thời hạn (mặc định 7 ngày).
     * Vẫn giữ thư mục assets/uploads/documents chặn truy cập trực tiếp (.htaccess),
     * chỉ ai nhận được email có chữ ký hợp lệ mới tải được.
     */
    function blog_document_download_url(int $postId, string $documentPath, int $ttlSeconds = 604800): string
    {
        $exp = time() + max(300, $ttlSeconds);
        $docNorm = ltrim(str_replace('\\', '/', trim($documentPath)), '/');
        $secret = defined('SECURITY_KEY') ? (string) SECURITY_KEY : 'blog_doc_fallback';
        $key = hash_hmac('sha256', 'blog_doc_dl_v1', $secret);
        $sig = hash_hmac('sha256', 'doc_dl|' . $postId . '|' . $docNorm . '|' . $exp, $key);
        $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
        return $base . '/api/download-document.php?post_id=' . $postId . '&exp=' . $exp . '&sig=' . $sig;
    }
}

if (!function_exists('blog_verify_document_download_sig')) {
    function blog_verify_document_download_sig(int $postId, string $documentPath, int $exp, string $sig): bool
    {
        if ($postId <= 0 || $exp < time() || !preg_match('/\A[a-f0-9]{64}\z/', $sig)) {
            return false;
        }
        $docNorm = ltrim(str_replace('\\', '/', trim($documentPath)), '/');
        $secret = defined('SECURITY_KEY') ? (string) SECURITY_KEY : 'blog_doc_fallback';
        $key = hash_hmac('sha256', 'blog_doc_dl_v1', $secret);
        $expected = hash_hmac('sha256', 'doc_dl|' . $postId . '|' . $docNorm . '|' . $exp, $key);
        return hash_equals($expected, $sig);
    }
}

if (!function_exists('blog_should_attach_document_to_email')) {
    /**
     * Kiểm tra file tài liệu có an toàn để đính kèm trực tiếp vào MIME email không.
     * - Gmail chặn cứng (552-5.7.0 BlockedMessage) mọi email đính kèm .zip bên trong có chứa
     *   script/thực thi (.bat, .cmd, .ps1, .exe, .js, .vbs, .msi, .sh, .reg, .jar...) hoặc nén lồng/mã hóa.
     * - Amazon SES cũng giới hạn tổng dung lượng MIME 10MB (~7MB file gốc trước Base64).
     * Với các trường hợp này, trả về false để hệ thống gửi qua nút tải có chữ ký HMAC (vào thẳng Inbox 100%).
     */
    function blog_should_attach_document_to_email(string $fileReal, string $ext): bool
    {
        if (!is_file($fileReal)) {
            return false;
        }
        $size = (int) @filesize($fileReal);
        if ($size <= 0 || $size > 7 * 1024 * 1024) {
            return false;
        }
        $ext = strtolower(trim($ext));
        if ($ext !== 'zip') {
            return true;
        }

        $blockedInZip = [
            'ade','adp','apk','appx','appxbundle','bat','cab','chm','cmd','com','cpl',
            'diagcab','dll','dmg','ex','ex_','exe','gz','hta','img','ins','iso','isp',
            'jar','jnlp','js','jse','lib','lnk','mde','mjs','msc','msi','msix','msixbundle',
            'msp','mst','nsh','pif','ps1','ps1xml','ps2','psc1','py','rar','reg','scr',
            'sct','sh','shb','sys','tar','vb','vbe','vbs','vhd','vxd','wsc','wsf','wsh',
            'xll','zip','7z',
        ];

        if (class_exists('ZipArchive')) {
            $za = new ZipArchive();
            if ($za->open($fileReal) !== true) {
                return false;
            }
            $count = (int) $za->numFiles;
            for ($i = 0; $i < $count; $i++) {
                $stat = $za->statIndex($i);
                if (!is_array($stat)) {
                    $za->close();
                    return false;
                }
                if (!empty($stat['encryption_method'])) {
                    $za->close();
                    return false;
                }
                $entryName = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
                if ($entryName === '' || substr($entryName, -1) === '/') {
                    continue;
                }
                $innerExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                if ($innerExt !== '' && in_array($innerExt, $blockedInZip, true)) {
                    $za->close();
                    return false;
                }
            }
            $za->close();
            return true;
        }

        // Fallback không cần extension php-zip: quét tên entry trong Central Directory / Local Header của file ZIP
        $raw = @file_get_contents($fileReal, false, null, 0, min($size, 2 * 1024 * 1024));
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $offset = 0;
        $len = strlen($raw);
        $foundEntries = 0;
        while (($pos = strpos($raw, "PK\x03\x04", $offset)) !== false) {
            if ($pos + 30 > $len) {
                break;
            }
            $hdr = unpack('vver/vflag/vmethod/vmtime/vmdate/Vcrc/Vcsize/Vusize/vnamelen/vextralen', substr($raw, $pos + 4, 26));
            if (!is_array($hdr)) {
                return false;
            }
            // Bit 0 của general purpose bit flag = file ZIP có đặt mật khẩu
            if (($hdr['flag'] & 1) !== 0) {
                return false;
            }
            $nameLen = (int) $hdr['namelen'];
            if ($pos + 30 + $nameLen > $len) {
                return false;
            }
            $entryName = str_replace('\\', '/', substr($raw, $pos + 30, $nameLen));
            $foundEntries++;
            if ($entryName !== '' && substr($entryName, -1) !== '/') {
                $innerExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                if ($innerExt !== '' && in_array($innerExt, $blockedInZip, true)) {
                    return false;
                }
            }
            $offset = $pos + 30 + $nameLen + (int) $hdr['extralen'];
        }
        return $foundEntries > 0;
    }
}
