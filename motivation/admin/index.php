<?php
/**
 * Private Message of the Day admin. Behind a strong password.
 * noindex. CSRF on writes. Login rate-limited in api/motivation-admin.php.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/api/motivation-lib.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

$logged = false;
$csrf = '';
try {
    $pdo = poll_db();
    mot_init_schema($pdo);
    $sess = mot_session($pdo);
    if ($sess) {
        $logged = true;
        $csrf = (string)$sess['csrf'];
    }
} catch (Throwable $e) {
    $logged = false;
}

$asset = '54';
$styles = is_file(dirname(__DIR__, 2) . '/css/styles.css') ? (string)filemtime(dirname(__DIR__, 2) . '/css/styles.css') : $asset;
$motcss = is_file(dirname(__DIR__, 2) . '/css/motivation.css') ? (string)filemtime(dirname(__DIR__, 2) . '/css/motivation.css') : $asset;
$motjs = is_file(dirname(__DIR__, 2) . '/js/motivation-admin.js') ? (string)filemtime(dirname(__DIR__, 2) . '/js/motivation-admin.js') : $asset;
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Message of the Day Admin · Fox Valley Daily Digest</title>
  <link rel="icon" href="/images/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/css/styles.css?v=<?= htmlspecialchars($styles, ENT_QUOTES) ?>">
  <link rel="stylesheet" href="/css/motivation.css?v=<?= htmlspecialchars($motcss, ENT_QUOTES) ?>">
  <script src="/js/motivation-admin.js?v=<?= htmlspecialchars($motjs, ENT_QUOTES) ?>" defer></script>
</head>
<body class="mot-admin" data-logged="<?= $logged ? '1' : '0' ?>">
  <header class="mot-admin__bar">
    <div class="wrap">
      <p class="mot-admin__brand">
        <img src="/images/brand/river-fox-icon.svg" width="32" height="32" alt="">
        Message of the Day Admin
      </p>
      <p>
        <a href="/motivation/">View the Page</a>
        <?php if ($logged): ?>
          · <button type="button" id="mot-logout">Sign Out</button>
        <?php endif; ?>
      </p>
    </div>
  </header>
  <main class="wrap" id="mot-admin-main">
<?php if (!$logged): ?>
    <form class="mot-login" id="mot-login" method="post" action="/api/motivation-admin.php" autocomplete="off">
      <h1>Sign In</h1>
      <p>This page is private. Enter the admin password to add messages, schedule a day, or review neighbor notes.</p>
      <div class="field">
        <label for="mot-password">Password</label>
        <input id="mot-password" name="password" type="password" required maxlength="200" autocomplete="current-password">
      </div>
      <p class="mot-form__error" id="mot-login-err" role="alert" hidden></p>
      <button class="btn btn--gold" type="submit">Sign In</button>
    </form>
<?php else: ?>
    <div class="mot-admin__grid" id="mot-app" data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
      <section class="mot-card" id="mot-upcoming-card">
        <h2>Upcoming Days</h2>
        <p class="mot-hint">Paul’s scheduled or queued messages run first. Days without one use the curated rotation.</p>
        <div id="mot-upcoming"></div>
      </section>
      <div>
        <section class="mot-card" id="mot-compose-card">
          <h2>Add Your Message</h2>
          <form id="mot-compose" novalidate>
            <input type="hidden" name="id" id="mot-edit-id" value="">
            <div class="field">
              <label for="mot-msg">The Words</label>
              <textarea id="mot-msg" name="body" rows="4" required minlength="8" maxlength="800"></textarea>
            </div>
            <div class="field">
              <label for="mot-attr-mode">Attribution</label>
              <select id="mot-attr-mode" name="author_mode">
                <option value="default" selected>Paul Rogers, Editor</option>
                <option value="custom">A Custom Name</option>
                <option value="none">No Attribution</option>
              </select>
            </div>
            <div class="field" id="mot-attr-wrap" hidden>
              <label for="mot-attr">Custom Name</label>
              <input id="mot-attr" name="author" maxlength="160">
            </div>
            <div class="field">
              <label for="mot-when">When It Runs</label>
              <select id="mot-when" name="when">
                <option value="queue" selected>Add to the Queue (Next Open Day)</option>
                <option value="date">Pin to a Specific Date</option>
              </select>
            </div>
            <div class="field" id="mot-date-wrap" hidden>
              <label for="mot-date">Date</label>
              <input id="mot-date" name="scheduled_date" type="date">
            </div>
            <p class="mot-form__error" id="mot-compose-err" hidden></p>
            <p class="mot-form__ok" id="mot-compose-ok" hidden></p>
            <p class="actions">
              <button class="btn btn--gold" type="submit" id="mot-compose-btn">Save Message</button>
              <button class="btn" type="button" id="mot-compose-cancel" hidden>Cancel Edit</button>
            </p>
          </form>
        </section>
        <section class="mot-card" id="mot-mine-card" style="margin-top:1rem">
          <h2>Your Messages</h2>
          <div id="mot-mine"></div>
        </section>
        <section class="mot-card" id="mot-held-card" style="margin-top:1rem">
          <h2>Notes Held for Review</h2>
          <p class="mot-hint">Profanity is held automatically. A note is also hidden after three neighbor reports.</p>
          <div id="mot-held"></div>
        </section>
        <section class="mot-card" id="mot-preview-card" style="margin-top:1rem">
          <h2>Preview a Day</h2>
          <form id="mot-preview-form" class="actions">
            <div class="field" style="flex:1;margin:0">
              <label for="mot-preview-date">Date</label>
              <input id="mot-preview-date" type="date" required>
            </div>
            <button class="btn btn--gold" type="submit" style="align-self:end">Preview</button>
          </form>
          <div id="mot-preview-out" style="margin-top:0.8rem"></div>
        </section>
      </div>
    </div>
<?php endif; ?>
  </main>
</body>
</html>
