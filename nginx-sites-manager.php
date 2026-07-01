<?php
declare(strict_types=1);

session_start();

const NGINX_AVAILABLE_DIR = '/etc/nginx/sites-available';
const NGINX_ENABLED_DIR = '/etc/nginx/sites-enabled';

// Optional basic auth. Set both values before exposing this page beyond localhost/VPN.
const BASIC_AUTH_USER = '';
const BASIC_AUTH_PASS = '';

if (BASIC_AUTH_USER !== '' || BASIC_AUTH_PASS !== '') {
    $user = $_SERVER['PHP_AUTH_USER'] ?? '';
    $pass = $_SERVER['PHP_AUTH_PW'] ?? '';

    if (!hash_equals(BASIC_AUTH_USER, $user) || !hash_equals(BASIC_AUTH_PASS, $pass)) {
        header('WWW-Authenticate: Basic realm="Nginx Sites Manager"');
        header('HTTP/1.0 401 Unauthorized');
        echo 'Authentication required.';
        exit;
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = null;
$error = null;

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sitePath(string $name): string
{
    if ($name === '' || $name !== basename($name) || strpos($name, "\0") !== false) {
        throw new RuntimeException('Invalid site file name.');
    }

    return NGINX_AVAILABLE_DIR . DIRECTORY_SEPARATOR . $name;
}

function listSites(): array
{
    $entries = @scandir(NGINX_AVAILABLE_DIR);
    if ($entries === false) {
        throw new RuntimeException('Cannot read ' . NGINX_AVAILABLE_DIR . '.');
    }

    $sites = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || strpos($entry, '.') === 0) {
            continue;
        }

        if (preg_match('/_\d{8}_\d{6}$/', $entry) === 1) {
            continue;
        }

        $path = sitePath($entry);
        if (is_file($path) && is_readable($path)) {
            $sites[] = $entry;
        }
    }

    natcasesort($sites);
    return array_values($sites);
}

function enabledTargetFor(string $name): ?string
{
    $enabledPath = NGINX_ENABLED_DIR . DIRECTORY_SEPARATOR . $name;
    if (!is_link($enabledPath)) {
        return null;
    }

    $target = readlink($enabledPath);
    return $target === false ? null : $target;
}

function saveSite(string $name, string $content): string
{
    $path = sitePath($name);
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Site file does not exist or is not readable.');
    }

    if (!is_writable($path) || !is_writable(dirname($path))) {
        throw new RuntimeException('Site file or directory is not writable by the web server user.');
    }

    $backupPath = $path . '_' . date('Ymd_His');
    if (!copy($path, $backupPath)) {
        throw new RuntimeException('Could not create backup: ' . $backupPath);
    }

    $tempPath = tempnam(dirname($path), '.' . basename($path) . '.tmp.');
    if ($tempPath === false) {
        throw new RuntimeException('Could not create temporary file.');
    }

    $existingPerms = fileperms($path) & 0777;
    $bytesWritten = file_put_contents($tempPath, $content, LOCK_EX);
    if ($bytesWritten === false) {
        @unlink($tempPath);
        throw new RuntimeException('Could not write temporary file. Backup kept at: ' . $backupPath);
    }

    @chmod($tempPath, $existingPerms);

    if (!rename($tempPath, $path)) {
        @unlink($tempPath);
        throw new RuntimeException('Could not replace site file. Backup kept at: ' . $backupPath);
    }

    return $backupPath;
}

try {
    $sites = listSites();
    $selected = $_GET['site'] ?? ($sites[0] ?? '');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            throw new RuntimeException('Invalid form token. Reload the page and try again.');
        }

        $selected = (string)($_POST['site'] ?? '');
        $content = (string)($_POST['content'] ?? '');
        $backupPath = saveSite($selected, $content);
        $message = 'Saved ' . $selected . '. Backup created: ' . $backupPath;
        $sites = listSites();
    }

    if ($selected !== '' && !in_array($selected, $sites, true)) {
        $selected = $sites[0] ?? '';
    }

    $selectedPath = $selected === '' ? '' : sitePath($selected);
    $content = $selectedPath === '' ? '' : (string)file_get_contents($selectedPath);
} catch (Throwable $exception) {
    $sites = $sites ?? [];
    $selected = $selected ?? '';
    $content = $content ?? '';
    $error = $exception->getMessage();
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nginx Sites Manager</title>
    <style>
        :root {
            --bg: #f4f1ea;
            --panel: #fffdf8;
            --text: #1e2528;
            --muted: #667174;
            --line: #d8d1c6;
            --accent: #0b6b5b;
            --accent-dark: #084e43;
            --danger: #9a3412;
            --success: #166534;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            background:
                linear-gradient(135deg, rgba(11, 107, 91, 0.11), transparent 35%),
                repeating-linear-gradient(90deg, rgba(30, 37, 40, 0.035) 0 1px, transparent 1px 22px),
                var(--bg);
            color: var(--text);
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
        }

        .shell {
            display: grid;
            grid-template-columns: 280px minmax(0, 1fr);
            gap: 18px;
            width: min(1500px, calc(100vw - 32px));
            margin: 16px auto;
        }

        .sidebar,
        .editor {
            background: color-mix(in srgb, var(--panel) 94%, white);
            border: 1px solid var(--line);
            border-radius: 8px;
            box-shadow: 0 18px 50px rgba(30, 37, 40, 0.08);
        }

        .sidebar { padding: 14px; }
        .editor { padding: 16px; min-width: 0; }

        h1 {
            margin: 0 0 6px;
            font-size: clamp(1.25rem, 2vw, 1.8rem);
            letter-spacing: 0;
        }

        .path,
        .status {
            color: var(--muted);
            font-size: 0.84rem;
            overflow-wrap: anywhere;
        }

        .site-list {
            display: grid;
            gap: 8px;
            margin-top: 16px;
        }

        .site-link {
            display: block;
            padding: 10px 11px;
            border: 1px solid var(--line);
            border-radius: 7px;
            color: var(--text);
            text-decoration: none;
            background: #fffaf1;
        }

        .site-link.active {
            border-color: var(--accent);
            background: #eaf5ef;
            font-weight: 700;
        }

        .site-link small {
            display: block;
            margin-top: 4px;
            color: var(--muted);
            font-weight: 400;
            overflow-wrap: anywhere;
        }

        .toolbar {
            display: flex;
            align-items: end;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 12px;
        }

        textarea {
            width: 100%;
            min-height: calc(100vh - 175px);
            resize: vertical;
            border: 1px solid var(--line);
            border-radius: 8px;
            padding: 14px;
            background: #111819;
            color: #f4f1ea;
            font: 0.95rem/1.5 ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
            tab-size: 4;
            outline-color: var(--accent);
            white-space: pre;
        }

        button {
            border: 0;
            border-radius: 7px;
            padding: 11px 16px;
            background: var(--accent);
            color: white;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        button:hover { background: var(--accent-dark); }

        .notice {
            margin: 0 0 12px;
            padding: 11px 12px;
            border-radius: 7px;
            border: 1px solid currentColor;
            overflow-wrap: anywhere;
        }

        .notice.success { color: var(--success); background: #ecfdf3; }
        .notice.error { color: var(--danger); background: #fff7ed; }

        @media (max-width: 850px) {
            .shell { grid-template-columns: 1fr; }
            textarea { min-height: 65vh; }
            .toolbar { align-items: stretch; flex-direction: column; }
            button { width: 100%; }
        }
    </style>
</head>
<body>
    <main class="shell">
        <aside class="sidebar" aria-label="Available sites">
            <h1>Nginx Sites</h1>
            <div class="path"><?= h(NGINX_AVAILABLE_DIR) ?></div>

            <nav class="site-list">
                <?php if ($sites === []): ?>
                    <div class="status">No readable site files found.</div>
                <?php endif; ?>

                <?php foreach ($sites as $site): ?>
                    <?php $enabledTarget = enabledTargetFor($site); ?>
                    <a class="site-link <?= $site === $selected ? 'active' : '' ?>" href="?site=<?= rawurlencode($site) ?>">
                        <?= h($site) ?>
                        <small><?= $enabledTarget === null ? 'not enabled' : 'enabled -> ' . h($enabledTarget) ?></small>
                    </a>
                <?php endforeach; ?>
            </nav>
        </aside>

        <section class="editor" aria-label="Site editor">
            <?php if ($message !== null): ?>
                <p class="notice success"><?= h($message) ?></p>
            <?php endif; ?>

            <?php if ($error !== null): ?>
                <p class="notice error"><?= h($error) ?></p>
            <?php endif; ?>

            <?php if ($selected !== ''): ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="site" value="<?= h($selected) ?>">

                    <div class="toolbar">
                        <div>
                            <h1><?= h($selected) ?></h1>
                            <div class="status"><?= h(sitePath($selected)) ?></div>
                        </div>
                        <button type="submit">Save backup and write file</button>
                    </div>

                    <textarea name="content" spellcheck="false" wrap="off"><?= h($content) ?></textarea>
                </form>
            <?php else: ?>
                <div class="status">Select a site file to edit.</div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>