<?php
// admin/editor.php — Unified folder-tree editor (UI Overhaul Phase 2).
// Renders the full Building -> Side -> Wall -> Link tree with modals for all CRUD.

error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../app/core/functions.php';

require_login();

$error_message = '';
$success_message = '';

// --- Image upload helper (duplicated from manage_wall.php intentionally —
// will be extracted to a shared connector in a future phase).
function editor_handle_image_upload($file_input_name) {
    if (!isset($_FILES[$file_input_name]) || $_FILES[$file_input_name]['error'] !== UPLOAD_ERR_OK) {
        return ['path' => null];
    }
    $file = $_FILES[$file_input_name];
    $max_size = 500 * 1024;
    if ($file['size'] > $max_size) {
        return ['error' => 'Image too large (500KB max).'];
    }
    $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, $allowed)) {
        return ['error' => 'Only JPG, PNG, GIF, WEBP images are allowed.'];
    }
    $upload_dir = __DIR__ . '/../assets/images/';
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }
    $new_filename = uniqid('', true) . '_' . basename($file['name']);
    $destination = $upload_dir . $new_filename;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return ['error' => 'Failed to save uploaded image.'];
    }
    return ['path' => 'assets/images/' . $new_filename];
}

// --- POST handler --------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    // AJAX-only actions return JSON directly and skip the PRG redirect.
    if ($action === 'reorder_links') {
        // Hard-isolate this endpoint so any PHP notice/warning can't corrupt the JSON
        // response. We capture and log them instead of inlining them in the body.
        @ini_set('display_errors', '0');
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();

        header('Content-Type: application/json');

        $wall_id = $_POST['wall_id'] ?? '';
        $link_ids = $_POST['link_ids'] ?? [];
        if (!is_array($link_ids)) { $link_ids = []; }

        $code = 200;
        $payload = ['ok' => true];

        try {
            if ($wall_id === '' || empty($link_ids)) {
                $code = 400;
                $payload = ['error' => 'wall_id and link_ids required'];
            } elseif (!reorder_links_for_wall($wall_id, $link_ids)) {
                $code = 500;
                $payload = ['error' => 'reorder failed'];
            }
        } catch (Throwable $t) {
            error_log('[editor:reorder_links] ' . $t->getMessage() . ' at ' . $t->getFile() . ':' . $t->getLine());
            $code = 500;
            $payload = ['error' => 'server error'];
        }

        $garbage = ob_get_clean();
        if ($garbage !== '') {
            error_log('[editor:reorder_links] suppressed pre-JSON output: ' . substr($garbage, 0, 500));
        }
        http_response_code($code);
        echo json_encode($payload);
        exit;
    }

    // Reveal all encrypted titles on a locked wall for this admin session (AJAX).
    if ($action === 'reveal_wall') {
        @ini_set('display_errors', '0');
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        header('Content-Type: application/json');

        $wall_id = trim($_POST['wall_id'] ?? '');
        $wall_password = (string)($_POST['wall_password'] ?? '');
        $code = 200;
        $payload = ['ok' => true];

        try {
            $wall = get_wall($wall_id);
            if (!$wall) {
                $code = 404;
                $payload = ['error' => 'wall not found'];
            } elseif (($wall['access_control']['type'] ?? '') !== 'password') {
                $payload = ['ok' => true, 'message' => 'Wall is not password-protected.'];
            } else {
                $hash = $wall['access_control']['password']['hash'] ?? null;
                $salt = $wall['access_control']['password']['salt'] ?? null;
                if (empty($hash) || empty($salt)) {
                    $code = 400;
                    $payload = ['error' => 'This locked wall has no password stored. Open Access and set the password again.'];
                } elseif ($wall_password === '' || !verify_password($wall_password, $hash, $salt)) {
                    $code = 400;
                    $payload = ['error' => 'Incorrect wall password.'];
                } else {
                    remember_editor_wall_password($wall_id, $wall_password);
                    $payload = ['ok' => true];
                }
            }
        } catch (Throwable $t) {
            error_log('[editor:reveal_wall] ' . $t->getMessage());
            $code = 500;
            $payload = ['error' => 'server error'];
        }

        $garbage = ob_get_clean();
        if ($garbage !== '') {
            error_log('[editor:reveal_wall] suppressed pre-JSON output: ' . substr($garbage, 0, 500));
        }
        http_response_code($code);
        echo json_encode($payload);
        exit;
    }

    // Decrypt a locked link's title/description for editing in the modal (AJAX).
    if ($action === 'unlock_link_fields') {
        @ini_set('display_errors', '0');
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        header('Content-Type: application/json');

        $link_id = trim($_POST['link_id'] ?? '');
        $wall_password = (string)($_POST['wall_password'] ?? '');
        $code = 200;
        $payload = ['ok' => true];

        try {
            $link = get_link($link_id);
            if (!$link) {
                $code = 404;
                $payload = ['error' => 'link not found'];
            } else {
                $wall = get_wall($link['wall_id']);
                if (!$wall) {
                    $code = 404;
                    $payload = ['error' => 'wall not found'];
                } elseif (($wall['access_control']['type'] ?? '') !== 'password') {
                    $payload = [
                        'ok' => true,
                        'title' => htmlspecialchars_decode((string)($link['title'] ?? ''), ENT_QUOTES),
                        'description' => htmlspecialchars_decode((string)($link['description'] ?? ''), ENT_QUOTES),
                    ];
                } else {
                    $hash = $wall['access_control']['password']['hash'] ?? null;
                    $salt = $wall['access_control']['password']['salt'] ?? null;
                    if (empty($hash) || empty($salt)) {
                        $code = 400;
                        $payload = ['error' => 'This locked wall has no password stored. Open Access and set the password again.'];
                    } elseif ($wall_password === '' || !verify_password($wall_password, $hash, $salt)) {
                        $code = 400;
                        $payload = ['error' => 'Incorrect wall password.'];
                    } else {
                        remember_editor_wall_password($link['wall_id'], $wall_password);
                        $visible = admin_visible_link_text($link, $wall);
                        $payload = [
                            'ok' => true,
                            'title' => $visible['title'],
                            'description' => $visible['description'],
                        ];
                    }
                }
            }
        } catch (Exception $e) {
            $code = 400;
            $payload = ['error' => $e->getMessage()];
        } catch (Throwable $t) {
            error_log('[editor:unlock_link_fields] ' . $t->getMessage());
            $code = 500;
            $payload = ['error' => 'server error'];
        }

        $garbage = ob_get_clean();
        if ($garbage !== '') {
            error_log('[editor:unlock_link_fields] suppressed pre-JSON output: ' . substr($garbage, 0, 500));
        }
        http_response_code($code);
        echo json_encode($payload);
        exit;
    }

    // Move or duplicate a single link onto another wall (AJAX).
    if ($action === 'relocate_link') {
        @ini_set('display_errors', '0');
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();

        header('Content-Type: application/json');

        $link_id = trim($_POST['link_id'] ?? '');
        $target_wall_id = trim($_POST['target_wall_id'] ?? '');
        $mode = $_POST['mode'] ?? 'move'; // move | duplicate
        $source_password = (string)($_POST['source_password'] ?? '');
        $target_password = (string)($_POST['target_password'] ?? '');

        $code = 200;
        $payload = ['ok' => true];

        try {
            if ($link_id === '' || $target_wall_id === '') {
                $code = 400;
                $payload = ['error' => 'link_id and target_wall_id required'];
            } elseif (!in_array($mode, ['move', 'duplicate'], true)) {
                $code = 400;
                $payload = ['error' => 'mode must be move or duplicate'];
            } else {
                $link = get_link($link_id);
                $target_wall = get_wall($target_wall_id);
                if (!$link) {
                    $code = 404;
                    $payload = ['error' => 'link not found'];
                } elseif (!$target_wall) {
                    $code = 404;
                    $payload = ['error' => 'target wall not found'];
                } elseif ($link['wall_id'] === $target_wall_id) {
                    $code = 400;
                    $payload = ['error' => 'target wall must differ from the current wall'];
                } else {
                    $opts = [
                        'source_password' => $source_password,
                        'target_password' => $target_password,
                    ];
                    if ($mode === 'move') {
                        $n = move_links_to_wall([$link_id], $target_wall_id, $opts);
                        if ($n < 1) {
                            $code = 500;
                            $payload = ['error' => 'move failed'];
                        } else {
                            if ($source_password !== '') {
                                remember_editor_wall_password($link['wall_id'], $source_password);
                            }
                            if ($target_password !== '') {
                                remember_editor_wall_password($target_wall_id, $target_password);
                            }
                            $payload = ['ok' => true, 'mode' => 'move', 'link_id' => $link_id, 'target_wall_id' => $target_wall_id];
                        }
                    } else {
                        $n = duplicate_links_to_wall([$link_id], $target_wall_id, $opts);
                        if ($n < 1) {
                            $code = 500;
                            $payload = ['error' => 'duplicate failed'];
                        } else {
                            if ($source_password !== '') {
                                remember_editor_wall_password($link['wall_id'], $source_password);
                            }
                            if ($target_password !== '') {
                                remember_editor_wall_password($target_wall_id, $target_password);
                            }
                            $payload = ['ok' => true, 'mode' => 'duplicate', 'link_id' => $link_id, 'target_wall_id' => $target_wall_id];
                        }
                    }
                }
            }
        } catch (Exception $e) {
            // Expected validation/crypto failures — return the message to the UI.
            $code = 400;
            $payload = ['error' => $e->getMessage()];
        } catch (Throwable $t) {
            error_log('[editor:relocate_link] ' . $t->getMessage() . ' at ' . $t->getFile() . ':' . $t->getLine());
            $code = 500;
            $payload = ['error' => 'server error'];
        }

        $garbage = ob_get_clean();
        if ($garbage !== '') {
            error_log('[editor:relocate_link] suppressed pre-JSON output: ' . substr($garbage, 0, 500));
        }
        http_response_code($code);
        echo json_encode($payload);
        exit;
    }

    try {
        switch ($action) {
            // --- Buildings ---
            case 'create_building':
                $name = trim($_POST['name'] ?? '');
                if ($name === '') { throw new Exception('Building name is required.'); }
                if (!create_building($name)) { throw new Exception('Failed to create building.'); }
                $success_message = 'Building created.';
                break;

            case 'update_building':
                $id = $_POST['id'] ?? '';
                $name = trim($_POST['name'] ?? '');
                if ($id === '' || $name === '') { throw new Exception('Building name is required.'); }
                if (!update_building($id, $name)) { throw new Exception('Failed to rename building.'); }
                $success_message = 'Building renamed.';
                break;

            case 'delete_building':
                $id = $_POST['id'] ?? '';
                if (!delete_building($id)) { throw new Exception('Failed to delete building.'); }
                $success_message = 'Building deleted.';
                break;

            // --- Sides ---
            case 'create_side':
                $building_id = $_POST['building_id'] ?? '';
                $name = trim($_POST['name'] ?? '');
                if ($building_id === '' || $name === '') { throw new Exception('Side name is required.'); }
                if (!create_side($building_id, $name)) {
                    throw new Exception('Failed to create side. (A building can have at most 4 sides.)');
                }
                $success_message = 'Side created.';
                break;

            case 'update_side':
                $id = $_POST['id'] ?? '';
                $name = trim($_POST['name'] ?? '');
                if ($id === '' || $name === '') { throw new Exception('Side name is required.'); }
                if (!update_side($id, $name)) { throw new Exception('Failed to rename side.'); }
                $success_message = 'Side renamed.';
                break;

            case 'delete_side':
                $id = $_POST['id'] ?? '';
                if (!delete_side($id)) { throw new Exception('Failed to delete side.'); }
                $success_message = 'Side deleted.';
                break;

            // --- Walls ---
            case 'create_wall':
                $side_id = $_POST['side_id'] ?? '';
                $name = trim($_POST['name'] ?? '');
                if ($side_id === '' || $name === '') { throw new Exception('Wall name is required.'); }
                if (!create_wall($side_id, $name)) { throw new Exception('Failed to create wall.'); }
                $success_message = 'Wall created.';
                break;

            case 'update_wall':
                $id = $_POST['id'] ?? '';
                $name = trim($_POST['name'] ?? '');
                if ($id === '' || $name === '') { throw new Exception('Wall name is required.'); }
                if (!update_wall($id, $name)) { throw new Exception('Failed to rename wall.'); }
                $success_message = 'Wall renamed.';
                break;

            case 'delete_wall':
                $id = $_POST['id'] ?? '';
                if (!delete_wall($id)) { throw new Exception('Failed to delete wall.'); }
                $success_message = 'Wall deleted.';
                break;

            case 'update_wall_access':
                $id = $_POST['id'] ?? '';
                $access_type = $_POST['access_type'] ?? 'public';
                $access_value = null;

                if ($access_type === 'password') {
                    // Empty password means "keep current" — update_wall_access preserves the hash.
                    $access_value = $_POST['access_password'] ?? '';
                } elseif ($access_type === 'codelist') {
                    $codelist_str = $_POST['access_codelist'] ?? '';
                    $access_value = array_filter(array_map('trim', preg_split('/[,\n\r]+/', $codelist_str)));
                    if (empty($access_value)) { $access_type = 'public'; }
                } elseif ($access_type === 'payment') {
                    $access_value = floatval($_POST['access_price'] ?? 0);
                }

                if (!update_wall_access($id, $access_type, $access_value)) {
                    throw new Exception('Failed to update access.');
                }
                $success_message = 'Access updated.';
                break;

            // --- Links ---
            case 'create_link':
            case 'update_link':
                $wall_id = $_POST['wall_id'] ?? '';
                $link_id = $_POST['id'] ?? '';
                $title = trim($_POST['link_title'] ?? '');
                $url = trim($_POST['link_url'] ?? '');
                $description = $_POST['link_description'] ?? '';

                if ($wall_id === '' || $url === '') {
                    throw new Exception('URL is required.');
                }
                if (!filter_var($url, FILTER_VALIDATE_URL)) {
                    throw new Exception('URL is not valid.');
                }

                $wall_for_link = get_wall($wall_id);
                if (!$wall_for_link) { throw new Exception('Wall not found.'); }

                $is_protected = ($wall_for_link['access_control']['type'] ?? '') === 'password';
                $wall_password = (string)($_POST['wall_password_for_encryption'] ?? '');
                // Prefer a password already revealed for this admin session.
                if ($wall_password === '' && $is_protected) {
                    $wall_password = (string)(get_editor_wall_password($wall_id) ?? '');
                }
                $pw_hash = $wall_for_link['access_control']['password']['hash'] ?? null;
                $pw_salt = $wall_for_link['access_control']['password']['salt'] ?? null;

                $current_link = ($action === 'update_link') ? get_link($link_id) : null;
                if ($action === 'update_link' && !$current_link) {
                    throw new Exception('Link not found.');
                }

                // Placeholders from the tree mean "keep stored ciphertext" — don't encrypt them.
                $title_placeholders = ['[encrypted]', '[locked — reveal wall]', '[decrypt failed]'];
                $keep_title = $action === 'update_link' && $is_protected
                    && ($title === '' || in_array($title, $title_placeholders, true));
                $keep_description = $action === 'update_link' && $is_protected
                    && $description === '';

                if ($action === 'create_link' && $title === '') {
                    throw new Exception('Title and URL are required.');
                }
                if ($action === 'update_link' && !$keep_title && $title === '') {
                    throw new Exception('Title is required.');
                }

                $needs_encryption = $is_protected && (
                    $action === 'create_link'
                    || !$keep_title
                    || !$keep_description
                );

                if ($needs_encryption) {
                    if (empty($pw_hash) || empty($pw_salt)) {
                        throw new Exception(
                            'This locked wall has no password stored. Open Access on the wall, set the password again, then retry.'
                        );
                    }
                    if ($wall_password === '') {
                        throw new Exception('Wall password is required to save encrypted link text.');
                    }
                    if (!verify_password($wall_password, $pw_hash, $pw_salt)) {
                        throw new Exception('Incorrect wall password.');
                    }
                    remember_editor_wall_password($wall_id, $wall_password);
                }

                $image_result = editor_handle_image_upload('link_image');
                if (isset($image_result['error'])) { throw new Exception($image_result['error']); }

                if ($is_protected) {
                    if ($keep_title) {
                        $stored_title = $current_link['title'];
                    } else {
                        $stored_title = encrypt_data($title, $wall_password);
                        if ($stored_title === false) {
                            throw new Exception('Failed to encrypt link title.');
                        }
                    }
                    if ($keep_description) {
                        $stored_description = $current_link['description'] ?? '';
                    } else {
                        $stored_description = encrypt_data($description, $wall_password);
                        if ($stored_description === false) {
                            throw new Exception('Failed to encrypt link description.');
                        }
                    }
                } else {
                    $stored_title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
                    $stored_description = htmlspecialchars($description, ENT_QUOTES, 'UTF-8');
                }

                $link_data = [
                    'title' => $stored_title,
                    'url' => $url,
                    'description' => $stored_description,
                    'image' => $image_result['path'],
                ];

                if ($action === 'create_link') {
                    if (!create_link($wall_id, $link_data)) {
                        throw new Exception('Failed to create link.');
                    }
                    $success_message = 'Link added.';
                } else {
                    // Update — preserve existing image unless replaced or explicitly deleted.
                    $existing_image = $current_link['image'] ?? null;

                    if (!empty($_POST['delete_image']) && $existing_image) {
                        $disk_path = __DIR__ . '/../' . $existing_image;
                        if (file_exists($disk_path)) { @unlink($disk_path); }
                        $existing_image = null;
                    }

                    if ($image_result['path'] === null) {
                        $link_data['image'] = $existing_image;
                    } else {
                        // New image replaces old — delete the old file.
                        if ($existing_image) {
                            $old_disk = __DIR__ . '/../' . $existing_image;
                            if (file_exists($old_disk)) { @unlink($old_disk); }
                        }
                    }

                    if (!update_link($link_id, $link_data)) {
                        throw new Exception('Failed to update link.');
                    }
                    $success_message = 'Link updated.';
                }
                break;

            case 'delete_link':
                $id = $_POST['id'] ?? '';
                if (!delete_link($id)) { throw new Exception('Failed to delete link.'); }
                $success_message = 'Link deleted.';
                break;

            default:
                throw new Exception('Unknown action.');
        }
    } catch (Exception $e) {
        $error_message = $e->getMessage();
    }

    // PRG: redirect on success so refresh doesn't resubmit.
    if ($error_message === '') {
        $flash = urlencode($success_message);
        header('Location: editor.php?ok=' . $flash);
        exit;
    }
}

if (isset($_GET['ok']) && $_GET['ok'] !== '') {
    $success_message = $_GET['ok'];
}

// --- Data fetch (build the tree) ----------------------------------------
$db = get_db();
$buildings = $db['buildings'] ?? [];
$all_sides = $db['sides'] ?? [];
$all_walls = $db['walls'] ?? [];
$all_links = $db['links'] ?? [];

// Index for fast lookup
$sides_by_building = [];
foreach ($all_sides as $s) {
    $sides_by_building[$s['building_id']][] = $s;
}
$walls_by_side = [];
foreach ($all_walls as $w) {
    $walls_by_side[$w['side_id']][] = $w;
}
$links_by_wall = [];
foreach ($all_links as $l) {
    $links_by_wall[$l['wall_id']][] = $l;
}

// Flat list of walls for the relocate (move/duplicate) picker, labeled Building / Side / Wall.
$wall_picker_options = [];
foreach ($buildings as $b) {
    foreach ($sides_by_building[$b['id']] ?? [] as $s) {
        foreach ($walls_by_side[$s['id']] ?? [] as $w) {
            $wall_picker_options[] = [
                'id' => $w['id'],
                'label' => $b['name'] . ' / ' . $s['name'] . ' / ' . $w['name'],
                'access' => $w['access_control']['type'] ?? 'public',
            ];
        }
    }
}
$wall_access_by_id = [];
foreach ($wall_picker_options as $opt) {
    $wall_access_by_id[$opt['id']] = $opt['access'];
}

$csrf = generate_csrf_token();

function access_label($wall) {
    $type = $wall['access_control']['type'] ?? 'public';
    switch ($type) {
        case 'public':          return ['Public', 'tree__badge'];
        case 'password':        return ['Locked', 'tree__badge tree__badge--locked'];
        case 'codelist':        return ['Codes', 'tree__badge tree__badge--locked'];
        case 'payment':         return ['Paid', 'tree__badge tree__badge--paid'];
        case 'email_allowlist': return ['Email', 'tree__badge tree__badge--locked'];
        default:                return [ucfirst($type), 'tree__badge'];
    }
}
?>
<!DOCTYPE html>
<html lang="en"<?= theme_html_attr() ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editor &middot; Admin</title>
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf) ?>">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cstyle%3E.bg{fill:%232563eb}.brick{fill:%23ffffff}@media(prefers-color-scheme:dark){.bg{fill:%233b82f6}}%3C/style%3E%3Crect class='bg' width='32' height='32' rx='7'/%3E%3Crect class='brick' x='5' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='12.5' y='13.5' width='7' height='5' rx='1.5'/%3E%3Crect class='brick' x='21.5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='21' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='21' width='10' height='5' rx='1.5'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="../assets/css/app.css">
</head>
<body>
    <div class="container container--wide">
        <header class="app-header">
            <h1>Editor</h1>
            <nav class="app-header__nav">
                <a href="index.php">Buildings</a>
                <a href="settings.php">Settings</a>
                <a href="../index.php">View site</a>
                <a href="logout.php" class="danger">Sign out</a>
            </nav>
        </header>

        <?php if ($success_message): ?>
            <div class="message message--success"><?= htmlspecialchars($success_message) ?></div>
        <?php endif; ?>
        <?php if ($error_message): ?>
            <div class="message message--error"><?= htmlspecialchars($error_message) ?></div>
        <?php endif; ?>

        <div class="tree-toolbar">
            <div>
                <button type="button" class="btn"
                        data-modal="modal-name"
                        data-action="create_building"
                        data-title="Create building"
                        data-label="Building name">
                    New building
                </button>
            </div>
            <div class="tree-toolbar__hint">Drag links to reorder, or drop onto another wall to move/duplicate. Hover a node for actions.</div>
        </div>

        <div class="tree">
            <?php if (empty($buildings)): ?>
                <div class="tree__empty">
                    No buildings yet. Click <strong>New building</strong> to get started.
                </div>
            <?php else: ?>
                <?php foreach ($buildings as $b): ?>
                    <details data-tree-id="<?= htmlspecialchars($b['id']) ?>">
                        <summary>
                            <div class="tree__row">
                                <span class="tree__chevron">&#x25B6;</span>
                                <span class="tree__icon">B</span>
                                <span class="tree__name"><?= htmlspecialchars($b['name']) ?></span>
                                <span class="tree__actions">
                                    <a class="btn btn--ghost btn--sm" href="../building.php?id=<?= htmlspecialchars($b['id']) ?>" target="_blank" rel="noopener noreferrer" title="Open public page">Share</a>
                                    <button type="button" class="btn btn--ghost btn--sm"
                                            data-modal="modal-name"
                                            data-action="create_side"
                                            data-building-id="<?= htmlspecialchars($b['id']) ?>"
                                            data-title="New side in <?= htmlspecialchars($b['name'], ENT_QUOTES) ?>"
                                            data-label="Side name">Add side</button>
                                    <button type="button" class="btn btn--ghost btn--sm"
                                            data-modal="modal-name"
                                            data-action="update_building"
                                            data-id="<?= htmlspecialchars($b['id']) ?>"
                                            data-name="<?= htmlspecialchars($b['name'], ENT_QUOTES) ?>"
                                            data-title="Rename building"
                                            data-label="Building name">Rename</button>
                                    <form method="post" style="display:inline;" onsubmit="return confirm('Delete this building and all its contents?');">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="delete_building">
                                        <input type="hidden" name="id" value="<?= htmlspecialchars($b['id']) ?>">
                                        <button type="submit" class="btn btn--ghost btn--sm" style="color: var(--color-danger);">Delete</button>
                                    </form>
                                </span>
                            </div>
                        </summary>
                        <div class="tree__children">
                            <?php
                            $b_sides = $sides_by_building[$b['id']] ?? [];
                            if (empty($b_sides)): ?>
                                <div class="tree__children-empty">No sides yet.</div>
                            <?php else: foreach ($b_sides as $s): ?>
                                <details data-tree-id="<?= htmlspecialchars($s['id']) ?>">
                                    <summary>
                                        <div class="tree__row">
                                            <span class="tree__chevron">&#x25B6;</span>
                                            <span class="tree__icon">S</span>
                                            <span class="tree__name"><?= htmlspecialchars($s['name']) ?></span>
                                            <span class="tree__actions">
                                                <a class="btn btn--ghost btn--sm" href="../side.php?id=<?= htmlspecialchars($s['id']) ?>" target="_blank" rel="noopener noreferrer">Share</a>
                                                <button type="button" class="btn btn--ghost btn--sm"
                                                        data-modal="modal-name"
                                                        data-action="create_wall"
                                                        data-side-id="<?= htmlspecialchars($s['id']) ?>"
                                                        data-title="New wall in <?= htmlspecialchars($s['name'], ENT_QUOTES) ?>"
                                                        data-label="Wall name">Add wall</button>
                                                <button type="button" class="btn btn--ghost btn--sm"
                                                        data-modal="modal-name"
                                                        data-action="update_side"
                                                        data-id="<?= htmlspecialchars($s['id']) ?>"
                                                        data-name="<?= htmlspecialchars($s['name'], ENT_QUOTES) ?>"
                                                        data-title="Rename side"
                                                        data-label="Side name">Rename</button>
                                                <form method="post" style="display:inline;" onsubmit="return confirm('Delete this side and all its contents?');">
                                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                                    <input type="hidden" name="action" value="delete_side">
                                                    <input type="hidden" name="id" value="<?= htmlspecialchars($s['id']) ?>">
                                                    <button type="submit" class="btn btn--ghost btn--sm" style="color: var(--color-danger);">Delete</button>
                                                </form>
                                            </span>
                                        </div>
                                    </summary>
                                    <div class="tree__children">
                                        <?php
                                        $s_walls = $walls_by_side[$s['id']] ?? [];
                                        if (empty($s_walls)): ?>
                                            <div class="tree__children-empty">No walls yet.</div>
                                        <?php else: foreach ($s_walls as $w):
                                            [$badge_text, $badge_class] = access_label($w);
                                            $is_protected = ($w['access_control']['type'] ?? 'public') === 'password';
                                            $price = $w['access_control']['payment']['price'] ?? 0;
                                            $w_links = $links_by_wall[$w['id']] ?? [];
                                            $wall_needs_reveal = false;
                                            if ($is_protected) {
                                                foreach ($w_links as $_lcheck) {
                                                    $vis = admin_visible_link_text($_lcheck, $w);
                                                    if ($vis['encrypted'] && !$vis['revealed']) {
                                                        $wall_needs_reveal = true;
                                                        break;
                                                    }
                                                }
                                            }
                                            $wall_revealed = $is_protected && get_editor_wall_password($w['id']) !== null;
                                        ?>
                                            <details class="tree__wall" data-tree-id="<?= htmlspecialchars($w['id']) ?>" data-wall-drop="<?= htmlspecialchars($w['id']) ?>" data-wall-name="<?= htmlspecialchars($w['name'], ENT_QUOTES) ?>" data-wall-access="<?= htmlspecialchars($w['access_control']['type'] ?? 'public') ?>">
                                                <summary>
                                                    <div class="tree__row">
                                                        <span class="tree__chevron">&#x25B6;</span>
                                                        <span class="tree__icon">W</span>
                                                        <span class="tree__name"><?= htmlspecialchars($w['name']) ?></span>
                                                        <span class="<?= $badge_class ?>" title="Access type"><?= htmlspecialchars($badge_text) ?></span>
                                                        <?php if ($wall_revealed): ?>
                                                            <span class="tree__badge" title="Titles visible in this admin session">Revealed</span>
                                                        <?php endif; ?>
                                                        <span class="tree__actions">
                                                            <a class="btn btn--ghost btn--sm" href="<?= htmlspecialchars(wall_short_url($w)) ?>" target="_blank" rel="noopener noreferrer" title="Open share link">Share</a>
                                                            <?php if ($wall_needs_reveal): ?>
                                                            <button type="button" class="btn btn--ghost btn--sm"
                                                                    data-reveal-wall="<?= htmlspecialchars($w['id']) ?>"
                                                                    data-wall-name="<?= htmlspecialchars($w['name'], ENT_QUOTES) ?>">Reveal titles</button>
                                                            <?php endif; ?>
                                                            <button type="button" class="btn btn--ghost btn--sm"
                                                                    data-modal="modal-link"
                                                                    data-mode="create"
                                                                    data-wall-id="<?= htmlspecialchars($w['id']) ?>"
                                                                    data-wall-protected="<?= $is_protected ? '1' : '0' ?>">Add link</button>
                                                            <button type="button" class="btn btn--ghost btn--sm"
                                                                    data-modal="modal-access"
                                                                    data-id="<?= htmlspecialchars($w['id']) ?>"
                                                                    data-access-type="<?= htmlspecialchars($w['access_control']['type'] ?? 'public') ?>"
                                                                    data-price="<?= htmlspecialchars((string)$price) ?>">Access</button>
                                                            <a class="btn btn--ghost btn--sm" href="wall_settings.php?wall_id=<?= htmlspecialchars($w['id']) ?>">Settings</a>
                                                            <button type="button" class="btn btn--ghost btn--sm"
                                                                    data-modal="modal-name"
                                                                    data-action="update_wall"
                                                                    data-id="<?= htmlspecialchars($w['id']) ?>"
                                                                    data-name="<?= htmlspecialchars($w['name'], ENT_QUOTES) ?>"
                                                                    data-title="Rename wall"
                                                                    data-label="Wall name">Rename</button>
                                                            <form method="post" style="display:inline;" onsubmit="return confirm('Delete this wall and all its links?');">
                                                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                                                <input type="hidden" name="action" value="delete_wall">
                                                                <input type="hidden" name="id" value="<?= htmlspecialchars($w['id']) ?>">
                                                                <button type="submit" class="btn btn--ghost btn--sm" style="color: var(--color-danger);">Delete</button>
                                                            </form>
                                                        </span>
                                                    </div>
                                                </summary>
                                                <div class="tree__children tree__wall-links" data-wall-drop="<?= htmlspecialchars($w['id']) ?>">
                                                    <?php if (empty($w_links)): ?>
                                                        <div class="tree__children-empty">No links yet. Drop a link here to move or duplicate it.</div>
                                                    <?php else: foreach ($w_links as $l):
                                                        $visible = admin_visible_link_text($l, $w);
                                                        $display_title = $visible['title'];
                                                        $display_description = $visible['description'];
                                                        $title_encrypted = !empty($visible['encrypted']);
                                                    ?>
                                                        <div class="tree__link-row" draggable="true"
                                                             data-link-id="<?= htmlspecialchars($l['id']) ?>"
                                                             data-wall-id="<?= htmlspecialchars($w['id']) ?>"
                                                             data-link-title="<?= htmlspecialchars($display_title, ENT_QUOTES) ?>"
                                                             data-title-encrypted="<?= $title_encrypted && !$visible['revealed'] ? '1' : '0' ?>">
                                                            <span class="tree__drag-handle" title="Drag to reorder or onto another wall">&#x2630;</span>
                                                            <span class="tree__chevron tree__chevron--leaf">&middot;</span>
                                                            <span class="tree__icon">L</span>
                                                            <span class="tree__name tree__name--link"><?= htmlspecialchars($display_title) ?></span>
                                                            <span class="tree__url"><?= htmlspecialchars($l['url']) ?></span>
                                                            <span class="tree__actions">
                                                                <a class="btn btn--ghost btn--sm" href="<?= htmlspecialchars($l['url']) ?>" target="_blank" rel="noopener noreferrer">Open</a>
                                                                <?php if (count($wall_picker_options) > 1): ?>
                                                                <button type="button" class="btn btn--ghost btn--sm"
                                                                        data-relocate-link
                                                                        data-link-id="<?= htmlspecialchars($l['id']) ?>"
                                                                        data-wall-id="<?= htmlspecialchars($w['id']) ?>"
                                                                        data-link-title="<?= htmlspecialchars($display_title, ENT_QUOTES) ?>"
                                                                        data-title-encrypted="<?= $title_encrypted && !$visible['revealed'] ? '1' : '0' ?>">To wall…</button>
                                                                <?php endif; ?>
                                                                <button type="button" class="btn btn--ghost btn--sm"
                                                                        data-modal="modal-link"
                                                                        data-mode="edit"
                                                                        data-wall-id="<?= htmlspecialchars($w['id']) ?>"
                                                                        data-wall-protected="<?= $is_protected ? '1' : '0' ?>"
                                                                        data-id="<?= htmlspecialchars($l['id']) ?>"
                                                                        data-link-title="<?= htmlspecialchars($display_title, ENT_QUOTES) ?>"
                                                                        data-link-url="<?= htmlspecialchars($l['url'], ENT_QUOTES) ?>"
                                                                        data-link-description="<?= htmlspecialchars($display_description, ENT_QUOTES) ?>"
                                                                        data-link-image="<?= htmlspecialchars($l['image'] ?? '', ENT_QUOTES) ?>">Edit</button>
                                                                <form method="post" style="display:inline;" onsubmit="return confirm('Delete this link?');">
                                                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                                                    <input type="hidden" name="action" value="delete_link">
                                                                    <input type="hidden" name="id" value="<?= htmlspecialchars($l['id']) ?>">
                                                                    <button type="submit" class="btn btn--ghost btn--sm" style="color: var(--color-danger);">Delete</button>
                                                                </form>
                                                            </span>
                                                        </div>
                                                    <?php endforeach; endif; ?>
                                                </div>
                                            </details>
                                        <?php endforeach; endif; ?>
                                    </div>
                                </details>
                            <?php endforeach; endif; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- Modal: Name (create/rename Building/Side/Wall) -->
    <!-- ============================================================ -->
    <div class="modal-backdrop" id="modal-name" data-modal-root>
        <form class="modal" method="post" data-modal-form>
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" data-field="action">
            <input type="hidden" name="id" data-field="id">
            <input type="hidden" name="building_id" data-field="building_id">
            <input type="hidden" name="side_id" data-field="side_id">

            <div class="modal__header">
                <span class="modal__title" data-field="title">Rename</span>
                <button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button>
            </div>
            <div class="modal__body">
                <div class="field">
                    <label data-field="label">Name</label>
                    <input type="text" name="name" data-field="name" required autofocus>
                </div>
            </div>
            <div class="modal__footer">
                <button type="button" class="btn btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="btn">Save</button>
            </div>
        </form>
    </div>

    <!-- ============================================================ -->
    <!-- Modal: Link (create/edit) -->
    <!-- ============================================================ -->
    <div class="modal-backdrop" id="modal-link" data-modal-root>
        <form class="modal modal--wide" method="post" enctype="multipart/form-data" data-modal-form>
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" data-field="action">
            <input type="hidden" name="id" data-field="id">
            <input type="hidden" name="wall_id" data-field="wall_id">

            <div class="modal__header">
                <span class="modal__title" data-field="title">Add link</span>
                <button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button>
            </div>
            <div class="modal__body">
                <div data-field="protected_warn" style="display: none;">
                    <div class="message message--warn">
                        Locked wall — titles are encrypted for visitors. As admin you can view them after revealing the wall (or enter the password here when adding/changing title text).
                    </div>
                    <div class="field" style="display: flex; gap: var(--space-2); align-items: end;">
                        <div style="flex: 1;">
                            <label>Wall password</label>
                            <input type="password" name="wall_password_for_encryption" data-field="wall_password" autocomplete="off">
                        </div>
                        <button type="button" class="btn btn--secondary" data-field="unlock_fields" style="display: none; margin-bottom: 2px;">Unlock fields</button>
                    </div>
                    <p data-field="unlock_hint" style="display: none; margin: var(--space-2) 0 0; color: var(--color-text-subtle); font-size: var(--text-xs);">
                        If the title already shows correctly above, you can edit URL/image without re-entering the password. Enter it only when changing the title or description.
                    </p>
                </div>

                <div class="field">
                    <label>Title</label>
                    <input type="text" name="link_title" data-field="link_title" required>
                </div>
                <div class="field">
                    <label>URL</label>
                    <input type="url" name="link_url" placeholder="https://example.com" data-field="link_url" required>
                </div>
                <div class="field">
                    <label>Description</label>
                    <textarea name="link_description" rows="2" data-field="link_description"></textarea>
                </div>
                <div class="field">
                    <label>Image (max 500KB)</label>
                    <input type="file" name="link_image" accept="image/*">
                </div>
                <div class="field" data-field="current_image_block" style="display: none;">
                    <label>Current image</label>
                    <img data-field="current_image_preview" alt="" style="width: 56px; height: 56px; object-fit: cover; border-radius: var(--radius-sm); display: block; margin-bottom: var(--space-2);">
                    <label style="font-weight: 400; color: var(--color-text-muted); font-size: var(--text-sm);">
                        <input type="checkbox" name="delete_image" value="1" style="width: auto; margin-right: var(--space-1);"> Remove current image
                    </label>
                </div>
            </div>
            <div class="modal__footer">
                <button type="button" class="btn btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="btn">Save</button>
            </div>
        </form>
    </div>

    <!-- ============================================================ -->
    <!-- Modal: Move / Duplicate link to another wall -->
    <!-- ============================================================ -->
    <div class="modal-backdrop" id="modal-relocate" data-modal-root>
        <div class="modal" role="dialog" aria-labelledby="relocate-title">
            <div class="modal__header">
                <span class="modal__title" id="relocate-title">Move or duplicate link</span>
                <button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button>
            </div>
            <div class="modal__body">
                <p class="tree-relocate__summary" data-field="summary" style="margin-top: 0; color: var(--color-text-muted); font-size: var(--text-sm);"></p>
                <div class="field" data-field="target_wrap">
                    <label for="relocate-target">Target wall</label>
                    <select id="relocate-target" data-field="target_wall_id" required>
                        <option value="">Select a wall…</option>
                        <?php foreach ($wall_picker_options as $opt): ?>
                            <option value="<?= htmlspecialchars($opt['id']) ?>"
                                    data-access="<?= htmlspecialchars($opt['access']) ?>"><?= htmlspecialchars($opt['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field" data-field="source_password_wrap" style="display: none;">
                    <label for="relocate-source-password">Source wall password</label>
                    <input type="password" id="relocate-source-password" data-field="source_password" autocomplete="off" placeholder="Unlocks the current wall's titles">
                </div>
                <div class="field" data-field="target_password_wrap" style="display: none;">
                    <label for="relocate-target-password">Target wall password</label>
                    <input type="password" id="relocate-target-password" data-field="target_password" autocomplete="off" placeholder="Encrypts titles on the locked wall">
                </div>
                <p data-field="password_hint" style="display: none; margin: 0; color: var(--color-text-muted); font-size: var(--text-xs);"></p>
                <p style="margin: 0; color: var(--color-text-subtle); font-size: var(--text-xs);">
                    <strong>Move</strong> relocates the link. <strong>Duplicate</strong> keeps the original and places a copy on the target.
                </p>
            </div>
            <div class="modal__footer">
                <button type="button" class="btn btn--ghost" data-modal-close>Cancel</button>
                <button type="button" class="btn btn--secondary" data-relocate-mode="duplicate">Duplicate</button>
                <button type="button" class="btn" data-relocate-mode="move">Move</button>
            </div>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- Modal: Access control (tabs: Public / Password / Codelist / Pay) -->
    <!-- ============================================================ -->
    <div class="modal-backdrop" id="modal-access" data-modal-root>
        <form class="modal modal--wide" method="post" data-modal-form>
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="update_wall_access">
            <input type="hidden" name="id" data-field="id">
            <input type="hidden" name="access_type" data-field="access_type">

            <div class="modal__header">
                <span class="modal__title">Wall access</span>
                <button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button>
            </div>
            <div class="modal__body">
                <div class="tabs" role="tablist">
                    <button type="button" class="tab" data-tab="public">Public</button>
                    <button type="button" class="tab" data-tab="password">Password</button>
                    <button type="button" class="tab" data-tab="codelist">Codelist</button>
                    <button type="button" class="tab" data-tab="email_allowlist">Email&nbsp;allowlist</button>
                    <button type="button" class="tab" data-tab="payment">Payment</button>
                </div>

                <div class="tab-panel" data-tab-panel="public">
                    <p style="color: var(--color-text-muted); font-size: var(--text-sm); margin: 0;">
                        Anyone with the link can view this wall.
                    </p>
                </div>

                <div class="tab-panel" data-tab-panel="password">
                    <p style="color: var(--color-text-muted); font-size: var(--text-sm);">
                        Visitors must enter a single password. Link titles and descriptions are encrypted at rest with this password.
                    </p>
                    <div class="field">
                        <label>Password</label>
                        <input type="password" name="access_password" placeholder="Leave blank to keep current password" autocomplete="new-password">
                    </div>
                </div>

                <div class="tab-panel" data-tab-panel="codelist">
                    <p style="color: var(--color-text-muted); font-size: var(--text-sm);">
                        Provide multiple codes — visitors enter any one of them. Comma- or newline-separated.
                    </p>
                    <div class="field">
                        <label>Codes</label>
                        <textarea name="access_codelist" rows="4" placeholder="code1, code2, code3"></textarea>
                    </div>
                </div>

                <div class="tab-panel" data-tab-panel="email_allowlist">
                    <p style="color: var(--color-text-muted); font-size: var(--text-sm);">
                        Visitors enter their email at the wall to verify access. Their email must
                        already be on the allowlist (managed on the wall's Settings page).
                    </p>
                    <p style="font-size: var(--text-sm);">
                        <a data-field="settings_link" href="wall_settings.php">Manage allowlist for this wall &rarr;</a>
                    </p>
                </div>

                <div class="tab-panel" data-tab-panel="payment">
                    <p style="color: var(--color-text-muted); font-size: var(--text-sm);">
                        Charge a one-time fee via Stripe. Configure your Stripe keys in <a href="settings.php">Settings</a> first.
                    </p>
                    <div class="message message--warn" style="font-size: var(--text-xs);">
                        Frontend payment enforcement is not yet implemented (tracked as LWI-002). Walls set to Payment currently behave as Public on the public site.
                    </div>
                    <div class="field">
                        <label>Price (USD)</label>
                        <input type="number" name="access_price" step="0.01" min="0" placeholder="5.00" data-field="access_price">
                    </div>
                </div>
            </div>
            <div class="modal__footer">
                <button type="button" class="btn btn--ghost" data-modal-close>Cancel</button>
                <button type="submit" class="btn">Save access</button>
            </div>
        </form>
    </div>

    <script>
        // ---- Tree expansion persistence ----
        (function() {
            const STORAGE_KEY = 'lwi_editor_open';
            const open = new Set(JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]'));

            document.querySelectorAll('details[data-tree-id]').forEach(d => {
                const id = d.dataset.treeId;
                if (open.has(id)) d.open = true;
                d.addEventListener('toggle', () => {
                    if (d.open) open.add(id); else open.delete(id);
                    localStorage.setItem(STORAGE_KEY, JSON.stringify([...open]));
                });
            });

            // Stop summary clicks on action buttons from toggling the details.
            document.querySelectorAll('.tree__actions').forEach(el => {
                el.addEventListener('click', e => e.stopPropagation());
            });
        })();

        // ---- Modal helpers ----
        const modals = {
            open(id, populate) {
                const root = document.getElementById(id);
                if (!root) return;
                // Reset form
                const form = root.querySelector('form');
                if (form) form.reset();
                // Populate
                if (typeof populate === 'function') populate(root);
                root.classList.add('is-open');
                // Focus first input
                const firstInput = root.querySelector('input:not([type=hidden]), textarea, select');
                if (firstInput) setTimeout(() => firstInput.focus(), 30);
            },
            close(root) {
                root.classList.remove('is-open');
            }
        };

        // Close on backdrop click or close button
        document.querySelectorAll('[data-modal-root]').forEach(root => {
            root.addEventListener('click', e => {
                if (e.target === root) modals.close(root);
            });
            root.querySelectorAll('[data-modal-close]').forEach(b => {
                b.addEventListener('click', () => modals.close(root));
            });
        });

        // Close on Escape
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') {
                document.querySelectorAll('.modal-backdrop.is-open').forEach(modals.close);
            }
        });

        // ---- Trigger wiring ----
        document.querySelectorAll('[data-modal]').forEach(btn => {
            btn.addEventListener('click', e => {
                const modalId = btn.dataset.modal;

                if (modalId === 'modal-name') {
                    modals.open(modalId, root => {
                        const set = (key, val) => {
                            const el = root.querySelector(`[data-field="${key}"]`);
                            if (!el) return;
                            if (el.tagName === 'INPUT' || el.tagName === 'SELECT' || el.tagName === 'TEXTAREA') {
                                el.value = val ?? '';
                            } else {
                                el.textContent = val ?? '';
                            }
                        };
                        set('action', btn.dataset.action || '');
                        set('id', btn.dataset.id || '');
                        set('building_id', btn.dataset.buildingId || '');
                        set('side_id', btn.dataset.sideId || '');
                        set('name', btn.dataset.name || '');
                        set('title', btn.dataset.title || 'Edit');
                        set('label', btn.dataset.label || 'Name');
                    });
                }

                else if (modalId === 'modal-link') {
                    modals.open(modalId, root => {
                        const mode = btn.dataset.mode; // 'create' or 'edit'
                        const isProtected = btn.dataset.wallProtected === '1';
                        root.querySelector('[data-field="action"]').value = mode === 'edit' ? 'update_link' : 'create_link';
                        root.querySelector('[data-field="title"]').textContent = mode === 'edit' ? 'Edit link' : 'Add link';
                        root.querySelector('[data-field="id"]').value = btn.dataset.id || '';
                        root.querySelector('[data-field="wall_id"]').value = btn.dataset.wallId || '';
                        root.querySelector('[data-field="link_title"]').value = btn.dataset.linkTitle || '';
                        root.querySelector('[data-field="link_url"]').value = btn.dataset.linkUrl || '';
                        root.querySelector('[data-field="link_description"]').value = btn.dataset.linkDescription || '';

                        // Protected wall warning
                        const warn = root.querySelector('[data-field="protected_warn"]');
                        const pwField = root.querySelector('[data-field="wall_password"]');
                        const unlockBtn = root.querySelector('[data-field="unlock_fields"]');
                        const unlockHint = root.querySelector('[data-field="unlock_hint"]');
                        if (warn) warn.style.display = isProtected ? 'block' : 'none';
                        // If titles are already visible, password is optional (server uses
                        // the revealed session password when needed).
                        const titleAlreadyVisible = mode === 'edit'
                            && btn.dataset.linkTitle
                            && btn.dataset.linkTitle !== '[encrypted]'
                            && btn.dataset.linkTitle !== '[locked — reveal wall]'
                            && btn.dataset.linkTitle !== '[decrypt failed]';
                        if (pwField) {
                            pwField.value = '';
                            pwField.required = isProtected && mode === 'create' && !titleAlreadyVisible;
                        }
                        if (unlockBtn) {
                            unlockBtn.style.display = (isProtected && mode === 'edit' && !titleAlreadyVisible) ? '' : 'none';
                            unlockBtn.disabled = false;
                        }
                        if (unlockHint) {
                            unlockHint.style.display = (isProtected && mode === 'edit') ? '' : 'none';
                        }

                        // Current image preview (edit mode only)
                        const imageBlock = root.querySelector('[data-field="current_image_block"]');
                        const imagePreview = root.querySelector('[data-field="current_image_preview"]');
                        if (mode === 'edit' && btn.dataset.linkImage) {
                            imagePreview.src = '../' + btn.dataset.linkImage;
                            imageBlock.style.display = 'block';
                        } else {
                            imageBlock.style.display = 'none';
                        }
                    });
                }

                else if (modalId === 'modal-access') {
                    modals.open(modalId, root => {
                        const wallId = btn.dataset.id || '';
                        const currentType = btn.dataset.accessType || 'public';
                        const price = btn.dataset.price || '';
                        root.querySelector('[data-field="id"]').value = wallId;
                        const accessPriceEl = root.querySelector('[data-field="access_price"]');
                        if (accessPriceEl) accessPriceEl.value = price;
                        const settingsLink = root.querySelector('[data-field="settings_link"]');
                        if (settingsLink) settingsLink.href = 'wall_settings.php?wall_id=' + encodeURIComponent(wallId);
                        activateTab(root, currentType);
                    });
                }
            });
        });

        // ---- Reveal locked wall titles for this admin session ----
        document.querySelectorAll('[data-reveal-wall]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.preventDefault();
                e.stopPropagation();
                const wallId = btn.dataset.revealWall;
                const wallName = btn.dataset.wallName || 'this wall';
                const password = prompt('Enter the password for "' + wallName + '" to show titles in the editor:');
                if (password === null) return;
                if (password === '') {
                    alert('Password is required.');
                    return;
                }
                const CSRF = document.querySelector('meta[name="csrf-token"]').content;
                const fd = new FormData();
                fd.append('csrf_token', CSRF);
                fd.append('action', 'reveal_wall');
                fd.append('wall_id', wallId);
                fd.append('wall_password', password);
                btn.disabled = true;
                fetch('editor.php', { method: 'POST', body: fd })
                    .then(async r => {
                        const data = await r.json().catch(() => ({}));
                        if (!r.ok || data.error) {
                            throw new Error(data.error || 'Reveal failed');
                        }
                        window.location = 'editor.php?ok=' + encodeURIComponent('Titles revealed for this session.');
                    })
                    .catch(err => {
                        console.error(err);
                        alert(err.message || 'Could not reveal titles.');
                        btn.disabled = false;
                    });
            });
        });

        // ---- Unlock encrypted title/description in the link edit modal ----
        (function() {
            const root = document.getElementById('modal-link');
            if (!root) return;
            const unlockBtn = root.querySelector('[data-field="unlock_fields"]');
            if (!unlockBtn) return;
            unlockBtn.addEventListener('click', () => {
                const CSRF = document.querySelector('meta[name="csrf-token"]').content;
                const linkId = root.querySelector('[data-field="id"]').value;
                const pwField = root.querySelector('[data-field="wall_password"]');
                const password = pwField ? pwField.value : '';
                if (!linkId) {
                    alert('No link selected.');
                    return;
                }
                if (!password) {
                    alert('Enter the wall password first.');
                    if (pwField) pwField.focus();
                    return;
                }
                unlockBtn.disabled = true;
                const fd = new FormData();
                fd.append('csrf_token', CSRF);
                fd.append('action', 'unlock_link_fields');
                fd.append('link_id', linkId);
                fd.append('wall_password', password);
                fetch('editor.php', { method: 'POST', body: fd })
                    .then(async r => {
                        const data = await r.json().catch(() => ({}));
                        if (!r.ok || data.error) {
                            throw new Error(data.error || 'Unlock failed');
                        }
                        root.querySelector('[data-field="link_title"]').value = data.title || '';
                        root.querySelector('[data-field="link_description"]').value = data.description || '';
                        if (pwField) pwField.required = true; // saving changed text needs the password
                    })
                    .catch(err => {
                        console.error(err);
                        alert(err.message || 'Could not unlock link fields.');
                    })
                    .finally(() => { unlockBtn.disabled = false; });
            });
        })();

        // ---- Tab switching inside the access modal ----
        function activateTab(root, name) {
            root.querySelectorAll('.tab').forEach(t => {
                t.classList.toggle('is-active', t.dataset.tab === name);
            });
            root.querySelectorAll('[data-tab-panel]').forEach(p => {
                const isActive = p.dataset.tabPanel === name;
                p.classList.toggle('is-active', isActive);
                // Disable inputs in inactive panels so their values don't block form
                // validation (e.g., a hidden "price" field can't trigger min-value errors).
                p.querySelectorAll('input, textarea, select').forEach(el => {
                    el.disabled = !isActive;
                });
            });
            const hidden = root.querySelector('[data-field="access_type"]');
            if (hidden) hidden.value = name;
        }
        document.querySelectorAll('#modal-access .tab').forEach(t => {
            t.addEventListener('click', () => activateTab(document.getElementById('modal-access'), t.dataset.tab));
        });

        // ---- Drag reorder (same wall) + move/duplicate to another wall ----
        (function() {
            const CSRF = document.querySelector('meta[name="csrf-token"]').content;
            const WALL_ACCESS = <?= json_encode($wall_access_by_id, JSON_UNESCAPED_SLASHES) ?>;
            let dragSrc = null;
            let relocateState = { linkId: '', sourceWallId: '', targetWallId: '', title: '', titleEncrypted: false };

            function clearMarkers(container) {
                if (!container) return;
                container.querySelectorAll('.tree__link-row').forEach(r => {
                    r.classList.remove('drop-above', 'drop-below');
                });
            }

            function clearWallHighlights() {
                document.querySelectorAll('.tree__wall.is-drop-target, .tree__wall-links.is-drop-target')
                    .forEach(el => el.classList.remove('is-drop-target'));
            }

            function wallDropIdFromEvent(e) {
                const zone = e.target.closest('[data-wall-drop]');
                return zone ? zone.dataset.wallDrop : '';
            }

            function cssEscape(value) {
                if (window.CSS && typeof CSS.escape === 'function') return CSS.escape(value);
                return String(value).replace(/"/g, '\\"');
            }

            function wallLabel(wallId) {
                const details = document.querySelector('.tree__wall[data-wall-drop="' + cssEscape(wallId) + '"]');
                return details ? (details.dataset.wallName || wallId) : wallId;
            }

            function wallAccess(wallId) {
                if (WALL_ACCESS[wallId]) return WALL_ACCESS[wallId];
                const details = document.querySelector('.tree__wall[data-wall-drop="' + cssEscape(wallId) + '"]');
                return details ? (details.dataset.wallAccess || 'public') : 'public';
            }

            function postReorder(wallId, orderedIds) {
                const fd = new FormData();
                fd.append('csrf_token', CSRF);
                fd.append('action', 'reorder_links');
                fd.append('wall_id', wallId);
                orderedIds.forEach(id => fd.append('link_ids[]', id));
                return fetch('editor.php', { method: 'POST', body: fd })
                    .then(r => r.ok ? r.json() : Promise.reject(r))
                    .catch(err => {
                        console.error('Reorder failed', err);
                        alert('Could not save the new order. Refresh and try again.');
                    });
            }

            function postRelocate(linkId, targetWallId, mode, sourcePassword, targetPassword) {
                const fd = new FormData();
                fd.append('csrf_token', CSRF);
                fd.append('action', 'relocate_link');
                fd.append('link_id', linkId);
                fd.append('target_wall_id', targetWallId);
                fd.append('mode', mode);
                fd.append('source_password', sourcePassword || '');
                fd.append('target_password', targetPassword || '');
                return fetch('editor.php', { method: 'POST', body: fd })
                    .then(async r => {
                        const data = await r.json().catch(() => ({}));
                        if (!r.ok || data.error) {
                            throw new Error(data.error || 'request failed');
                        }
                        return data;
                    });
            }

            function syncPasswordFields(root) {
                const select = root.querySelector('[data-field="target_wall_id"]');
                const targetId = relocateState.targetWallId || (select ? select.value : '');
                const srcLocked = wallAccess(relocateState.sourceWallId) === 'password';
                const tgtLocked = targetId ? wallAccess(targetId) === 'password' : false;

                const srcWrap = root.querySelector('[data-field="source_password_wrap"]');
                const tgtWrap = root.querySelector('[data-field="target_password_wrap"]');
                const srcInput = root.querySelector('[data-field="source_password"]');
                const tgtInput = root.querySelector('[data-field="target_password"]');
                const hint = root.querySelector('[data-field="password_hint"]');

                // Only need the source password when the stored title is actually ciphertext.
                const needSrc = srcLocked && !!relocateState.titleEncrypted;
                const needTgt = tgtLocked;
                const sameBoth = needSrc && needTgt;

                if (srcWrap) srcWrap.style.display = needSrc && !sameBoth ? '' : 'none';
                if (tgtWrap) {
                    tgtWrap.style.display = needTgt ? '' : 'none';
                    const label = tgtWrap.querySelector('label');
                    if (label) {
                        label.textContent = sameBoth
                            ? 'Wall password'
                            : 'Target wall password';
                    }
                    if (tgtInput) {
                        tgtInput.placeholder = sameBoth
                            ? 'Unlocks both walls (same password) or enter the target password'
                            : 'Encrypts titles on the locked wall';
                    }
                }
                // When both locked, collect one password in the target field and send as both.
                if (srcInput) {
                    srcInput.value = '';
                    srcInput.required = needSrc && !sameBoth;
                }
                if (tgtInput) {
                    tgtInput.value = '';
                    tgtInput.required = needTgt;
                }
                if (hint) {
                    if (needSrc || needTgt) {
                        hint.style.display = '';
                        hint.textContent = sameBoth
                            ? 'Both walls are locked. Enter a password that unlocks them so titles stay readable.'
                            : (needTgt
                                ? 'The target wall is locked — its password is required to encrypt the title.'
                                : 'The source wall is locked — its password is required to decrypt the title.');
                    } else {
                        hint.style.display = 'none';
                        hint.textContent = '';
                    }
                }
            }

            function openRelocateModal({ linkId, sourceWallId, targetWallId, title, titleEncrypted }) {
                relocateState = {
                    linkId: linkId || '',
                    sourceWallId: sourceWallId || '',
                    targetWallId: targetWallId || '',
                    title: title || 'Untitled link',
                    titleEncrypted: !!titleEncrypted,
                };
                modals.open('modal-relocate', root => {
                    const summary = root.querySelector('[data-field="summary"]');
                    const select = root.querySelector('[data-field="target_wall_id"]');
                    const targetWrap = root.querySelector('[data-field="target_wrap"]');

                    // Hide the source wall from the picker; preselect drop target when known.
                    [...select.options].forEach(opt => {
                        if (!opt.value) return;
                        opt.hidden = opt.value === relocateState.sourceWallId;
                        opt.disabled = opt.value === relocateState.sourceWallId;
                    });

                    const hasPreset = !!relocateState.targetWallId
                        && relocateState.targetWallId !== relocateState.sourceWallId;
                    if (targetWrap) targetWrap.style.display = hasPreset ? 'none' : '';
                    select.value = hasPreset ? relocateState.targetWallId : '';
                    select.required = !hasPreset;

                    if (summary) {
                        if (hasPreset) {
                            summary.textContent = '"' + relocateState.title + '" → ' + wallLabel(relocateState.targetWallId);
                        } else {
                            summary.textContent = 'Choose where to send "' + relocateState.title + '".';
                        }
                    }

                    syncPasswordFields(root);
                    select.onchange = () => {
                        // Selecting a wall via the picker clears any drag-preset so the
                        // chosen option drives password field visibility.
                        relocateState.targetWallId = select.value || '';
                        syncPasswordFields(root);
                    };
                });
            }

            // Modal action buttons
            document.querySelectorAll('#modal-relocate [data-relocate-mode]').forEach(btn => {
                btn.addEventListener('click', () => {
                    const mode = btn.dataset.relocateMode;
                    const root = document.getElementById('modal-relocate');
                    const select = root.querySelector('[data-field="target_wall_id"]');
                    const srcInput = root.querySelector('[data-field="source_password"]');
                    const tgtInput = root.querySelector('[data-field="target_password"]');
                    const target = relocateState.targetWallId || (select ? select.value : '');
                    if (!relocateState.linkId || !target) {
                        alert('Pick a target wall first.');
                        return;
                    }
                    if (target === relocateState.sourceWallId) {
                        alert('Target wall must be different from the current wall.');
                        return;
                    }

                    const needSrc = wallAccess(relocateState.sourceWallId) === 'password' && !!relocateState.titleEncrypted;
                    const needTgt = wallAccess(target) === 'password';
                    let sourcePassword = srcInput ? srcInput.value : '';
                    let targetPassword = tgtInput ? tgtInput.value : '';
                    if (needSrc && needTgt) {
                        // Single field (target) when both locked + encrypted.
                        const shared = targetPassword || sourcePassword;
                        sourcePassword = shared;
                        targetPassword = shared;
                    }
                    if (needSrc && !sourcePassword) {
                        alert('Enter the source wall password so the title can be decrypted.');
                        return;
                    }
                    if (needTgt && !targetPassword) {
                        alert('Enter the target wall password so the title can be encrypted.');
                        return;
                    }

                    btn.disabled = true;
                    postRelocate(relocateState.linkId, target, mode, sourcePassword, targetPassword)
                        .then(() => {
                            modals.close(document.getElementById('modal-relocate'));
                            // Reload so tree + encrypted placeholders stay consistent.
                            const verb = mode === 'duplicate' ? 'duplicated' : 'moved';
                            window.location = 'editor.php?ok=' + encodeURIComponent('Link ' + verb + '.');
                        })
                        .catch(err => {
                            console.error('Relocate failed', err);
                            alert(err.message || 'Could not move/duplicate the link.');
                        })
                        .finally(() => { btn.disabled = false; });
                });
            });

            // Per-link "To wall…" button
            document.querySelectorAll('[data-relocate-link]').forEach(btn => {
                btn.addEventListener('click', e => {
                    e.preventDefault();
                    e.stopPropagation();
                    openRelocateModal({
                        linkId: btn.dataset.linkId,
                        sourceWallId: btn.dataset.wallId,
                        title: btn.dataset.linkTitle || 'Untitled link',
                        titleEncrypted: btn.dataset.titleEncrypted === '1',
                    });
                });
            });

            // Drag handlers on link rows
            document.querySelectorAll('.tree__link-row[draggable="true"]').forEach(row => {
                row.addEventListener('dragstart', e => {
                    dragSrc = row;
                    row.classList.add('is-dragging');
                    e.dataTransfer.effectAllowed = 'copyMove';
                    e.dataTransfer.setData('text/plain', row.dataset.linkId);
                });
                row.addEventListener('dragend', () => {
                    row.classList.remove('is-dragging');
                    if (row.parentNode) clearMarkers(row.parentNode);
                    clearWallHighlights();
                    dragSrc = null;
                });
                row.addEventListener('dragover', e => {
                    if (!dragSrc) return;
                    // Same-wall reorder markers
                    if (dragSrc.dataset.wallId === row.dataset.wallId) {
                        e.preventDefault();
                        e.dataTransfer.dropEffect = 'move';
                        if (row === dragSrc) return;
                        clearWallHighlights();
                        const rect = row.getBoundingClientRect();
                        const mid = rect.top + rect.height / 2;
                        const above = e.clientY < mid;
                        row.classList.toggle('drop-above', above);
                        row.classList.toggle('drop-below', !above);
                        return;
                    }
                    // Cross-wall: treat the parent wall as the drop target.
                    const targetWall = wallDropIdFromEvent(e) || row.dataset.wallId;
                    if (!targetWall || targetWall === dragSrc.dataset.wallId) return;
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'copy';
                    clearMarkers(row.parentNode);
                    clearWallHighlights();
                    const wallEl = document.querySelector('.tree__wall[data-wall-drop="' + cssEscape(targetWall) + '"]');
                    const linksEl = document.querySelector('.tree__wall-links[data-wall-drop="' + cssEscape(targetWall) + '"]');
                    if (wallEl) wallEl.classList.add('is-drop-target');
                    if (linksEl) linksEl.classList.add('is-drop-target');
                });
                row.addEventListener('dragleave', () => {
                    row.classList.remove('drop-above', 'drop-below');
                });
                row.addEventListener('drop', e => {
                    if (!dragSrc || dragSrc === row) return;

                    // Same wall → reorder
                    if (dragSrc.dataset.wallId === row.dataset.wallId) {
                        e.preventDefault();
                        e.stopPropagation();
                        const rect = row.getBoundingClientRect();
                        const mid = rect.top + rect.height / 2;
                        if (e.clientY < mid) {
                            row.parentNode.insertBefore(dragSrc, row);
                        } else {
                            row.parentNode.insertBefore(dragSrc, row.nextSibling);
                        }
                        clearMarkers(row.parentNode);
                        clearWallHighlights();

                        const wallId = row.dataset.wallId;
                        const orderedIds = [...row.parentNode.querySelectorAll('.tree__link-row')]
                            .filter(r => r.dataset.wallId === wallId)
                            .map(r => r.dataset.linkId);
                        postReorder(wallId, orderedIds);
                        return;
                    }

                    // Other wall → open move/duplicate chooser
                    const targetWall = wallDropIdFromEvent(e) || row.dataset.wallId;
                    if (!targetWall || targetWall === dragSrc.dataset.wallId) return;
                    e.preventDefault();
                    e.stopPropagation();
                    clearMarkers(row.parentNode);
                    clearWallHighlights();
                    openRelocateModal({
                        linkId: dragSrc.dataset.linkId,
                        sourceWallId: dragSrc.dataset.wallId,
                        targetWallId: targetWall,
                        title: dragSrc.dataset.linkTitle || 'Untitled link',
                        titleEncrypted: dragSrc.dataset.titleEncrypted === '1',
                    });
                });
            });

            // Drop onto wall summary / empty children area
            document.querySelectorAll('[data-wall-drop]').forEach(zone => {
                zone.addEventListener('dragover', e => {
                    if (!dragSrc) return;
                    const targetWall = zone.dataset.wallDrop;
                    if (!targetWall || targetWall === dragSrc.dataset.wallId) return;
                    // If hovering a same-wall link row, the row handler owns reorder.
                    const overLink = e.target.closest('.tree__link-row');
                    if (overLink && overLink.dataset.wallId === dragSrc.dataset.wallId) return;
                    e.preventDefault();
                    e.dataTransfer.dropEffect = 'copy';
                    clearWallHighlights();
                    const wallEl = document.querySelector('.tree__wall[data-wall-drop="' + cssEscape(targetWall) + '"]');
                    const linksEl = document.querySelector('.tree__wall-links[data-wall-drop="' + cssEscape(targetWall) + '"]');
                    if (wallEl) wallEl.classList.add('is-drop-target');
                    if (linksEl) linksEl.classList.add('is-drop-target');
                });
                zone.addEventListener('dragleave', e => {
                    // Only clear when leaving the wall node entirely.
                    if (zone.contains(e.relatedTarget)) return;
                    zone.classList.remove('is-drop-target');
                });
                zone.addEventListener('drop', e => {
                    if (!dragSrc) return;
                    const targetWall = zone.dataset.wallDrop;
                    if (!targetWall || targetWall === dragSrc.dataset.wallId) return;
                    const overLink = e.target.closest('.tree__link-row');
                    if (overLink && overLink.dataset.wallId === dragSrc.dataset.wallId) return;
                    e.preventDefault();
                    e.stopPropagation();
                    clearWallHighlights();
                    openRelocateModal({
                        linkId: dragSrc.dataset.linkId,
                        sourceWallId: dragSrc.dataset.wallId,
                        targetWallId: targetWall,
                        title: dragSrc.dataset.linkTitle || 'Untitled link',
                        titleEncrypted: dragSrc.dataset.titleEncrypted === '1',
                    });
                });
            });
        })();
    </script>
    <?= theme_picker_html() ?>
</body>
</html>
