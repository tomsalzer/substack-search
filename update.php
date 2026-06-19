<?php
session_start();

// ── CONFIGURATION ─────────────────────────────────────────────────────────────
// Change this password before uploading to your server.
define('UPDATE_PASSWORD', 'changeme');

// Absolute path to your database file. Same value as in search.php.
define('DB_PATH', '/home/yourusername/private/randomwire_index.db');
// ─────────────────────────────────────────────────────────────────────────────

$error     = '';
$results   = [];
$logged_in = isset($_SESSION['rw_update_auth']) && $_SESSION['rw_update_auth'] === true;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    if ($_POST['password'] === UPDATE_PASSWORD) {
        $_SESSION['rw_update_auth'] = true;
        $logged_in = true;
    } else {
        $error = 'Incorrect password.';
    }
}

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: update.php');
    exit;
}

if ($logged_in && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['zipfile'])) {
    $upload = $_FILES['zipfile'];

    if ($upload['error'] !== UPLOAD_ERR_OK) {
        $error = 'Upload failed. Error code: ' . $upload['error'];
    } elseif (!preg_match('/\.zip$/i', $upload['name'])) {
        $error = 'Please upload a .zip file.';
    } elseif (!file_exists(DB_PATH)) {
        $error = 'Database not found at ' . DB_PATH . '. Check the DB_PATH setting at the top of update.php.';
    } else {
        try {
            $db = new SQLite3(DB_PATH);
            $db->busyTimeout(10000);
            $db->exec('PRAGMA journal_mode=WAL');

            $zip = new ZipArchive();
            if ($zip->open($upload['tmp_name']) !== true) {
                throw new Exception('Could not open zip file.');
            }

            // Load metadata from posts.csv inside the zip
            $meta      = [];
            $csv_index = $zip->locateName('posts.csv');
            if ($csv_index !== false) {
                $lines  = explode("\n", $zip->getFromIndex($csv_index));
                $header = str_getcsv(array_shift($lines));
                foreach ($lines as $line) {
                    $line = trim($line);
                    if (!$line) continue;
                    $row = array_combine($header, str_getcsv($line));
                    if ($row) {
                        $pid        = explode('.', $row['post_id'])[0];
                        $meta[$pid] = $row;
                    }
                }
            }

            $added = $skipped = 0;
            $log   = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!preg_match('#^posts/.+\.html$#', $name)) continue;

                $stat = $zip->statIndex($i);
                if ($stat['size'] < 500) { $skipped++; continue; }

                $html     = $zip->getFromIndex($i);
                $filename = basename($name, '.html');
                $parts    = explode('.', $filename, 2);
                $post_id  = $parts[0];
                $slug     = $parts[1] ?? '';

                // Strip tags to plain text
                $body = strip_tags(preg_replace('#<(script|style|nav|footer)[^>]*>.*?</\1>#is', '', $html));
                $body = trim(preg_replace('/\s+/', ' ', $body));
                $word_count = str_word_count($body);

                $m         = $meta[$post_id] ?? [];
                $title     = $m['title']     ?? str_replace('-', ' ', ucwords($slug, '-'));
                $subtitle  = $m['subtitle']  ?? '';
                $post_date = isset($m['post_date']) ? substr($m['post_date'], 0, 10) : '';
                $ptype     = $m['type']      ?? 'newsletter';
                $audience  = $m['audience']  ?? 'everyone';

                $stmt = $db->prepare("
                    INSERT OR REPLACE INTO posts
                    (post_id, slug, title, subtitle, post_date, type, audience, word_count, body_text)
                    VALUES (:pid, :slug, :title, :sub, :date, :type, :aud, :wc, :body)
                ");
                $stmt->bindValue(':pid',   $post_id,    SQLITE3_TEXT);
                $stmt->bindValue(':slug',  $slug,       SQLITE3_TEXT);
                $stmt->bindValue(':title', $title,      SQLITE3_TEXT);
                $stmt->bindValue(':sub',   $subtitle,   SQLITE3_TEXT);
                $stmt->bindValue(':date',  $post_date,  SQLITE3_TEXT);
                $stmt->bindValue(':type',  $ptype,      SQLITE3_TEXT);
                $stmt->bindValue(':aud',   $audience,   SQLITE3_TEXT);
                $stmt->bindValue(':wc',    $word_count, SQLITE3_INTEGER);
                $stmt->bindValue(':body',  $body,       SQLITE3_TEXT);
                $stmt->execute();

                // Sync FTS index
                $db->exec("DELETE FROM posts_fts WHERE post_id = '" . SQLite3::escapeString($post_id) . "'");
                $fts = $db->prepare("
                    INSERT INTO posts_fts(post_id, title, subtitle, body_text)
                    VALUES (:pid, :title, :sub, :body)
                ");
                $fts->bindValue(':pid',   $post_id,  SQLITE3_TEXT);
                $fts->bindValue(':title', $title,    SQLITE3_TEXT);
                $fts->bindValue(':sub',   $subtitle, SQLITE3_TEXT);
                $fts->bindValue(':body',  $body,     SQLITE3_TEXT);
                $fts->execute();

                $log[] = ($post_date ?: 'undated') . ' — ' . htmlspecialchars($title);
                $added++;
            }

            $zip->close();
            $db->close();
            $results = ['added' => $added, 'skipped' => $skipped, 'log' => $log];

        } catch (Exception $e) {
            $error = 'Error: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Archive — Update Index</title>
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f5f5f0; color: #1a1a1a; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 2rem; }
  .card { background: #fff; border: 1px solid #e0e0d8; border-radius: 10px; padding: 2rem; width: 100%; max-width: 560px; }
  h1 { font-size: 1.2rem; font-weight: 600; margin-bottom: 0.25rem; }
  .sub { font-size: 0.85rem; color: #888; margin-bottom: 1.5rem; }
  label { display: block; font-size: 0.875rem; font-weight: 500; margin-bottom: 0.4rem; }
  input[type=password], input[type=file] { width: 100%; padding: 0.5rem 0.75rem; font-size: 0.95rem; border: 1px solid #ccc; border-radius: 6px; background: #fafafa; margin-bottom: 1rem; }
  button { width: 100%; padding: 0.6rem; font-size: 0.95rem; background: #1a1a1a; color: #fff; border: none; border-radius: 6px; cursor: pointer; }
  button:hover { background: #333; }
  .error   { background: #fef2f2; border: 1px solid #fca5a5; border-radius: 6px; padding: 0.75rem 1rem; font-size: 0.875rem; color: #991b1b; margin-bottom: 1rem; }
  .success { background: #f0fdf4; border: 1px solid #86efac; border-radius: 6px; padding: 0.75rem 1rem; font-size: 0.875rem; color: #166534; margin-bottom: 1rem; }
  .log { margin-top: 1rem; max-height: 300px; overflow-y: auto; font-size: 0.8rem; color: #555; line-height: 1.8; border-top: 1px solid #e0e0d8; padding-top: 0.75rem; }
  .logout { font-size: 0.8rem; color: #888; text-align: right; margin-bottom: 1rem; }
  .logout a { color: #888; }
  .note { font-size: 0.8rem; color: #888; margin-top: 1rem; line-height: 1.5; }
</style>
</head>
<body>
<div class="card">
  <h1>Archive — Update Index</h1>
  <p class="sub">Upload a Substack export zip to add new posts to the search index.</p>

  <?php if (!$logged_in): ?>
    <?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="post">
      <label for="password">Password</label>
      <input type="password" name="password" id="password" autofocus>
      <button type="submit">Sign in</button>
    </form>

  <?php else: ?>
    <div class="logout"><a href="update.php?logout=1">Sign out</a></div>

    <?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <?php if ($results): ?>
      <div class="success">
        <strong>Done.</strong>
        Added or updated <?= $results['added'] ?> post<?= $results['added'] !== 1 ? 's' : '' ?>.
        <?php if ($results['skipped']): ?>
          Skipped <?= $results['skipped'] ?> stub<?= $results['skipped'] !== 1 ? 's' : '' ?>.
        <?php endif; ?>
      </div>
      <?php if ($results['log']): ?>
        <div class="log">
          <?php foreach ($results['log'] as $line): ?><?= $line ?><br><?php endforeach; ?>
        </div>
      <?php endif; ?>
      <p class="note">Your search index has been updated. <a href="index.html">Go to search &rarr;</a></p>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data">
      <label for="zipfile">Substack export zip</label>
      <input type="file" name="zipfile" id="zipfile" accept=".zip">
      <button type="submit">Upload and update index</button>
    </form>
    <p class="note">Re-uploading a zip that includes old posts is safe — existing entries will be updated, not duplicated.</p>
  <?php endif; ?>
</div>
</body>
</html>
