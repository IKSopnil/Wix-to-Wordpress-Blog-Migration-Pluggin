<?php
/*
Plugin Name: Wix Blog Migrator (Stable + Featured Images)
Description: Migrates Wix blog posts with clean content, full-resolution images, and proper featured images (Blocksy safe)
Version: 7.1
*/

if (!defined('ABSPATH')) exit;

/* ================= ADMIN UI ================= */

add_action('admin_menu', function () {
    add_menu_page(
        'Wix Migrator',
        'Wix Migrator',
        'manage_options',
        'wix-migrator',
        'wix_ui'
    );
});

function wix_ui() { ?>
    <div class="wrap">
        <h1>Wix Blog Migrator</h1>

        <?php if (isset($_POST['run_migration'])) : ?>
            <pre style="background:#0d1117;color:#7CFF7C;padding:15px;max-height:600px;overflow:auto;">
<?php
                echo "▶ Migration started...\n\n";
                wix_run();
?>
            </pre>
        <?php endif; ?>

        <form method="post">
            <input type="submit"
                   name="run_migration"
                   class="button button-primary button-large"
                   value="Run Migration">
        </form>
    </div>
<?php }

/* ================= HELPERS ================= */

function wix_get($url) {
    return wp_remote_get($url, [
        'timeout' => 60,
        'headers' => ['User-Agent' => 'Mozilla/5.0 (Wix Migration Bot)']
    ]);
}

function wix_clean_img_url($url) {
    return esc_url_raw(preg_replace('#/v1/.*$#', '', $url));
}

/* ================= MAIN RUNNER ================= */

function wix_run() {

    require_once ABSPATH.'wp-admin/includes/file.php';
    require_once ABSPATH.'wp-admin/includes/media.php';
    require_once ABSPATH.'wp-admin/includes/image.php';

    $sitemap = 'https://www.wsidminc.com/blog-posts-sitemap.xml';

    echo "Fetching sitemap...\n";

    $res = wix_get($sitemap);
    if (is_wp_error($res)) {
        echo "❌ Sitemap failed\n";
        return;
    }

    preg_match_all('/<loc>(.*?)<\/loc>/', wp_remote_retrieve_body($res), $m);
    $urls = array_unique($m[1] ?? []);

    echo "Found ".count($urls)." posts\n\n";

    foreach ($urls as $url) {
        wix_import_post(trim($url));
    }

    echo "\n✅ Migration complete\n";
}

/* ================= IMPORT SINGLE POST ================= */

function wix_import_post($url) {

    if (get_posts([
        'post_type'  => 'post',
        'meta_key'   => '_wix_url',
        'meta_value' => $url,
        'fields'     => 'ids'
    ])) {
        echo "⏭ Skipped: $url\n";
        return;
    }

    echo "➡ Importing: $url\n";

    $res = wix_get($url);
    if (is_wp_error($res)) {
        echo "❌ Page load failed\n";
        return;
    }

    $html = wp_remote_retrieve_body($res);
    if (!$html) {
        echo "❌ Empty page\n";
        return;
    }

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
    $xp = new DOMXPath($dom);

    /* ---------- TITLE ---------- */
    $titleNode = $xp->query('//h1')->item(0);
    if (!$titleNode) {
        echo "⚠ No title found\n";
        return;
    }
    $title = trim($titleNode->textContent);

    /* ---------- DATE ---------- */
    $date = current_time('mysql');
    $dateMeta = $xp->query("//meta[@property='article:published_time']/@content")->item(0);
    if ($dateMeta) {
        $date = gmdate('Y-m-d H:i:s', strtotime($dateMeta->nodeValue));
    }

    /* ---------- FEATURED IMAGE ---------- */
    $featured_img = null;

    $og = $xp->query("//meta[@property='og:image']/@content")->item(0);
    if ($og) {
        $featured_img = wix_clean_img_url($og->nodeValue);
    }

    if (!$featured_img && preg_match_all('/static\.wixstatic\.com\/media\/[^\s"\']+/i', $html, $img_matches)) {
        $featured_img = wix_clean_img_url($img_matches[0][0]);
    }

    /* ---------- ARTICLE ROOT ---------- */
    $article = $xp->query('//article')->item(0) ?: $xp->query('//main')->item(0);
    if (!$article) {
        echo "⚠ Article container not found\n";
        return;
    }

    /* ---------- CONTENT EXTRACTION ---------- */
    $content = '';
    $images = [];
    $i = 0;

    $nodes = $xp->query('.//p | .//h2 | .//h3 | .//h4 | .//ul | .//ol | .//blockquote | .//img', $article);

    foreach ($nodes as $node) {

        $text = trim(preg_replace('/\s+/', ' ', $node->textContent));

        /* ❌ REMOVE WIX META JUNK */
        if (
            preg_match('/\b\d+\s*(min|mins|minute|minutes)\s*read\b/i', $text) ||
            preg_match('/\b\d+\s*(day|days|hour|hours|week|weeks)\s*ago\b/i', $text) ||
            preg_match('/^by\s+/i', $text) ||
            preg_match('/^[A-Z][a-z]+(\s[A-Z][a-z]+){1,2}$/', $text)
        ) {
            continue;
        }

        if (stripos($text, 'Related Posts') !== false) break;
        if (in_array($text, ['Home','About Us','Our Services','Contact Us','Blog','More'])) continue;

        if ($node->nodeName === 'img') {

            $src = $node->getAttribute('data-src')
                ?: $node->getAttribute('data-image')
                ?: $node->getAttribute('src');

            if (!$src || str_starts_with($src, 'data:')) continue;

            $src = wix_clean_img_url($src);

            if ($featured_img && strpos($src, basename($featured_img)) !== false) continue;

            $key = "IMG_PLACEHOLDER_$i";
            $images[$key] = $src;

            $content .= "<img src=\"$key\" />\n\n";
            $i++;
            continue;
        }

        if ($text === '') continue;

        $tag = $node->nodeName;
        $content .= "<$tag>".esc_html($text)."</$tag>\n\n";
    }

    if (!$content) {
        echo "⚠ Clean content empty\n";
        return;
    }

    /* ---------- INSERT POST ---------- */
    $post_id = wp_insert_post([
        'post_title'   => wp_strip_all_tags($title),
        'post_content' => 'TEMP',
        'post_status'  => 'publish',
        'post_date'    => $date,
        'post_type'    => 'post'
    ]);

    if (is_wp_error($post_id)) {
        echo "❌ Insert failed\n";
        return;
    }

    update_post_meta($post_id, '_wix_url', esc_url_raw($url));

    /* ---------- FEATURED IMAGE DOWNLOAD ---------- */
    if ($featured_img) {
        $fid = media_sideload_image($featured_img, $post_id, null, 'id');
        if (!is_wp_error($fid)) {
            set_post_thumbnail($post_id, $fid);
        }
    }

    /* ---------- INLINE IMAGE DOWNLOAD ---------- */
    foreach ($images as $key => $remote) {
        $aid = media_sideload_image($remote, $post_id, null, 'id');
        if (is_wp_error($aid)) continue;

        $local = wp_get_attachment_url($aid);
        $content = str_replace($key, esc_url($local), $content);
    }

    /* ---------- FINAL SAVE ---------- */
    wp_update_post([
        'ID' => $post_id,
        'post_content' => $content
    ]);

    echo "✅ Imported successfully\n";
}
