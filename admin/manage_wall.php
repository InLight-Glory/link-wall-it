<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../app/core/functions.php';

require_login();

// --- Authentication and Initialization ---
$wall_id = $_GET['wall_id'] ?? null;
if (!$wall_id) {
    header('Location: index.php');
    exit;
}

$wall = get_wall($wall_id);
if (!$wall) {
    header('Location: index.php');
    exit;
}

// Get parents for breadcrumbs
$side = get_side($wall['side_id']);
$building = $side ? get_building($side['building_id']) : null;

$error_message = '';
$success_message = '';

// --- Helper function for image uploads ---
function handle_image_upload($file_input_name) {
    // Check if a file was uploaded
    if (isset($_FILES[$file_input_name]) && $_FILES[$file_input_name]['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES[$file_input_name];

        // 1. Check file size (500 KB limit)
        $max_size = 500 * 1024;
        if ($file['size'] > $max_size) {
            return ['error' => 'File is too large. Maximum size is 500KB.'];
        }

        // 2. Check MIME type
        $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime_type, $allowed_types)) {
            return ['error' => 'Invalid file type. Only JPG, PNG, GIF, and WEBP are allowed.'];
        }

        // 3. Move file
        $upload_dir = __DIR__ . '/../assets/images/';
        // Ensure directory exists
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }
        $new_filename = uniqid('', true) . '_' . basename($file['name']);
        $destination = $upload_dir . $new_filename;

        if (move_uploaded_file($file['tmp_name'], $destination)) {
            // Return the relative path for storage
            return ['path' => 'assets/images/' . $new_filename];
        } else {
            return ['error' => 'Failed to move uploaded file.'];
        }
    }
    // No file uploaded or an error occurred that wasn't UPLOAD_ERR_OK
    return ['path' => null];
}


// --- Form Handling ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    // Handle 'Update Access Control'
    if (isset($_POST['update_access'])) {
        $access_type = $_POST['access_type'] ?? 'public';
        $access_value = null;

        if ($access_type === 'password') {
            $access_value = $_POST['access_password'] ?? '';
            if (empty($access_value)) {
                // If password is empty, treat as making it public
                $access_type = 'public';
            }
        } elseif ($access_type === 'codelist') {
            $codelist_str = $_POST['access_codelist'] ?? '';
            // Split by comma, and also handle newlines
            $access_value = preg_split('/[,\n\r]+/', $codelist_str);
            // Filter out empty values that might result from trailing commas etc.
            $access_value = array_filter(array_map('trim', $access_value));
            if (empty($access_value)) {
                $access_type = 'public';
            }
        } elseif ($access_type === 'payment') {
            $access_value = $_POST['access_price'] ?? 0;
            if (empty($access_value) || floatval($access_value) <= 0) {
                // If price is not set or invalid, maybe revert to public or show error?
                // For simplicity, let's assume it's allowed but usually price should be > 0
                $access_value = 0;
            }
        }

        if (update_wall_access($wall_id, $access_type, $access_value)) {
            $success_message = 'Wall access control updated successfully!';
            $wall = get_wall($wall_id); // Refresh wall data
        } else {
            $error_message = 'Failed to update wall access control.';
        }
    }

    // Handle 'Create Link'
    elseif (isset($_POST['create_link'])) {
        $title = $_POST['link_title'] ?? '';
        $url = $_POST['link_url'] ?? '';
        $description = $_POST['link_description'] ?? '';

        if (empty($title) || empty($url)) {
            $error_message = 'Title and URL are required.';
        } elseif (!filter_var($url, FILTER_VALIDATE_URL)) {
            $error_message = 'The provided URL is not valid.';
        } else {
            $is_protected = $wall['access_control']['type'] === 'password';
            $password = $_POST['wall_password_for_encryption'] ?? '';
            $can_proceed = false;

            if ($is_protected) {
                if (verify_password($password, $wall['access_control']['password']['hash'], $wall['access_control']['password']['salt'])) {
                    $can_proceed = true;
                } else {
                    $error_message = 'Incorrect wall password. Cannot save link.';
                }
            } else {
                $can_proceed = true; // Not protected, so we can proceed
            }

            if ($can_proceed) {
                $image_result = handle_image_upload('link_image');
                if (isset($image_result['error'])) {
                    $error_message = $image_result['error'];
                } else {
                    $link_data = [
                        'title' => $is_protected ? encrypt_data($title, $password) : htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
                        'url' => $url, // We decided not to encrypt the URL
                        'description' => $is_protected ? encrypt_data($description, $password) : htmlspecialchars($description, ENT_QUOTES, 'UTF-8'),
                        'image' => $image_result['path'],
                    ];

                    if (create_link($wall_id, $link_data)) {
                        $success_message = 'Link created successfully!';
                    } else {
                        $error_message = 'Failed to create link.';
                    }
                }
            }
        }
    }
    // Handle 'Update Link'
    elseif (isset($_POST['update_link'])) {
        $link_id = $_POST['link_id'];
        $title = $_POST['link_title'] ?? '';
        $url = $_POST['link_url'] ?? '';
        $description = $_POST['link_description'] ?? '';

        if (empty($title) || empty($url)) {
            $error_message = 'Title and URL are required.';
        } elseif (!filter_var($url, FILTER_VALIDATE_URL)) {
            $error_message = 'The provided URL is not valid.';
        } else {
            $is_protected = $wall['access_control']['type'] === 'password';
            $password = $_POST['wall_password_for_encryption'] ?? '';
            $can_proceed = false;

            if ($is_protected) {
                if (verify_password($password, $wall['access_control']['password']['hash'], $wall['access_control']['password']['salt'])) {
                    $can_proceed = true;
                } else {
                    $error_message = 'Incorrect wall password. Cannot save link.';
                }
            } else {
                $can_proceed = true;
            }

            if ($can_proceed) {
                $current_link = get_link($link_id);
                $image_path = $current_link['image'];

                if (isset($_POST['delete_image']) && $_POST['delete_image'] == '1') {
                    if (!empty($image_path) && file_exists(__DIR__ . '/../' . $image_path)) {
                        unlink(__DIR__ . '/../' . $image_path);
                    }
                    $image_path = '';
                }

                $image_result = handle_image_upload('link_image');
                if (isset($image_result['error'])) {
                    $error_message = $image_result['error'];
                } else {
                    if ($image_result['path'] !== null) {
                        if (!empty($image_path) && file_exists(__DIR__ . '/../' . $image_path)) {
                            unlink(__DIR__ . '/../' . $image_path);
                        }
                        $image_path = $image_result['path'];
                    }

                    $link_data = [
                        'title' => $is_protected ? encrypt_data($title, $password) : htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
                        'url' => $url,
                        'description' => $is_protected ? encrypt_data($description, $password) : htmlspecialchars($description, ENT_QUOTES, 'UTF-8'),
                        'image' => $image_path,
                    ];

                    if (update_link($link_id, $link_data)) {
                        header('Location: manage_wall.php?wall_id=' . $wall_id . '&update=success');
                        exit;
                    } else {
                        $error_message = 'Failed to update link.';
                    }
                }
            }
        }
    }

    // Handle 'Delete Link'
    elseif (isset($_POST['action']) && $_POST['action'] === 'delete' && isset($_POST['id'])) {
        if (delete_link($_POST['id'])) {
            header('Location: manage_wall.php?wall_id=' . $wall_id . '&delete=success');
            exit;
        } else {
            $error_message = 'Failed to delete link.';
        }
    }
}

// --- Data Retrieval ---
$links = get_links_for_wall($wall_id);

if (isset($_GET['update']) && $_GET['update'] == 'success') {
    $success_message = 'Link updated successfully!';
}
if (isset($_GET['delete']) && $_GET['delete'] == 'success') {
    $success_message = 'Link deleted successfully!';
}

?>
<!DOCTYPE html>
<html lang="en"<?= theme_html_attr() ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($wall['name']) ?> &middot; Links</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cstyle%3E.bg{fill:%232563eb}.brick{fill:%23ffffff}@media(prefers-color-scheme:dark){.bg{fill:%233b82f6}}%3C/style%3E%3Crect class='bg' width='32' height='32' rx='7'/%3E%3Crect class='brick' x='5' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='12.5' y='13.5' width='7' height='5' rx='1.5'/%3E%3Crect class='brick' x='21.5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='21' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='21' width='10' height='5' rx='1.5'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="../assets/css/app.css">
</head>
<body>
    <div class="container container--wide">
        <header class="app-header">
            <h1><?= htmlspecialchars($wall['name']) ?></h1>
            <nav class="app-header__nav">
                <a href="editor.php">Editor</a>
                <a href="index.php">Buildings</a>
                <a href="settings.php">Settings</a>
                <a href="logout.php" class="danger">Sign out</a>
            </nav>
        </header>

        <nav class="breadcrumb">
            <a href="index.php">Buildings</a>
            <?php if ($building): ?>
                <span class="breadcrumb__sep">/</span>
                <a href="manage_building.php?building_id=<?= htmlspecialchars($building['id']) ?>"><?= htmlspecialchars($building['name']) ?></a>
            <?php endif; ?>
            <?php if ($side): ?>
                <span class="breadcrumb__sep">/</span>
                <a href="manage_side.php?side_id=<?= htmlspecialchars($side['id']) ?>"><?= htmlspecialchars($side['name']) ?></a>
            <?php endif; ?>
            <span class="breadcrumb__sep">/</span>
            <?= htmlspecialchars($wall['name']) ?>
        </nav>

        <?php if ($success_message): ?><div class="message message--success"><?= htmlspecialchars($success_message) ?></div><?php endif; ?>
        <?php if ($error_message): ?><div class="message message--error"><?= htmlspecialchars($error_message) ?></div><?php endif; ?>

        <section class="section">
            <div class="section__heading">
                <h2>Access</h2>
                <small>Current: <?= htmlspecialchars($wall['access_control']['type']) ?></small>
            </div>
            <form action="manage_wall.php?wall_id=<?= htmlspecialchars($wall_id) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <div class="field">
                    <label for="access_type">Access type</label>
                    <select name="access_type" id="access_type" onchange="toggleAccessInputs()">
                        <option value="public" <?= $wall['access_control']['type'] === 'public' ? 'selected' : '' ?>>Public</option>
                        <option value="password" <?= $wall['access_control']['type'] === 'password' ? 'selected' : '' ?>>Password</option>
                        <option value="codelist" <?= $wall['access_control']['type'] === 'codelist' ? 'selected' : '' ?>>Codelist</option>
                        <option value="payment" <?= $wall['access_control']['type'] === 'payment' ? 'selected' : '' ?>>Payment (Stripe)</option>
                    </select>
                </div>

                <div id="password_input" class="field" style="display: none;">
                    <label for="access_password">Password (leave empty to remove)</label>
                    <input type="password" name="access_password" id="access_password" placeholder="New password">
                </div>

                <div id="codelist_input" class="field" style="display: none;">
                    <label for="access_codelist">Codes (one per line or comma-separated)</label>
                    <textarea name="access_codelist" id="access_codelist" rows="4" placeholder="code1, code2, code3"></textarea>
                </div>

                <div id="payment_input" class="field" style="display: none;">
                    <label for="access_price">Price (USD)</label>
                    <input type="number" name="access_price" id="access_price" step="0.01" min="0.50" placeholder="5.00" value="<?= htmlspecialchars($wall['access_control']['payment']['price'] ?? '') ?>">
                </div>

                <button type="submit" name="update_access" class="btn">Update access</button>
            </form>

            <script>
                function toggleAccessInputs() {
                    var type = document.getElementById('access_type').value;
                    document.getElementById('password_input').style.display = (type === 'password') ? 'block' : 'none';
                    document.getElementById('codelist_input').style.display = (type === 'codelist') ? 'block' : 'none';
                    document.getElementById('payment_input').style.display  = (type === 'payment')  ? 'block' : 'none';
                }
                toggleAccessInputs();
            </script>
        </section>

        <section class="section">
            <div class="section__heading"><h2>Add link</h2></div>
            <form action="manage_wall.php?wall_id=<?= htmlspecialchars($wall_id) ?>" method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">

                <?php if ($wall['access_control']['type'] === 'password'): ?>
                    <div class="message message--warn">This wall is password-protected. Enter the wall password to encrypt the link.</div>
                    <div class="field">
                        <label for="wall_password_for_encryption">Wall password</label>
                        <input type="password" name="wall_password_for_encryption" id="wall_password_for_encryption" required>
                    </div>
                <?php endif; ?>

                <div class="field">
                    <label for="link_title">Title</label>
                    <input type="text" name="link_title" id="link_title" required>
                </div>

                <div class="field">
                    <label for="link_url">URL</label>
                    <input type="url" name="link_url" id="link_url" placeholder="https://example.com" required>
                </div>

                <div class="field">
                    <label for="link_description">Description</label>
                    <textarea name="link_description" id="link_description" rows="2"></textarea>
                </div>

                <div class="field">
                    <label for="link_image">Image (max 500KB)</label>
                    <input type="file" name="link_image" id="link_image">
                </div>

                <button type="submit" name="create_link" class="btn">Add link</button>
            </form>
        </section>

        <section class="section">
            <div class="section__heading"><h2>Links</h2></div>

            <?php if (empty($links)): ?>
                <div class="list__empty">No links yet. Add one above.</div>
            <?php else: ?>
                <div>
                    <?php foreach ($links as $link): ?>
                        <?php $is_editing = (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id']) && $_GET['id'] === $link['id']); ?>
                        <?php if ($is_editing): ?>
                            <div class="card">
                                <form action="manage_wall.php?wall_id=<?= htmlspecialchars($wall_id) ?>" method="post" enctype="multipart/form-data">
                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                    <input type="hidden" name="link_id" value="<?= htmlspecialchars($link['id']) ?>">

                                    <?php if ($wall['access_control']['type'] === 'password'): ?>
                                        <div class="message message--warn">Enter the wall password to save changes.</div>
                                        <div class="field">
                                            <label>Wall password</label>
                                            <input type="password" name="wall_password_for_encryption" required>
                                        </div>
                                    <?php endif; ?>

                                    <div class="field">
                                        <label>Title</label>
                                        <input type="text" name="link_title" value="<?= htmlspecialchars($link['title']) ?>" required autofocus>
                                    </div>
                                    <div class="field">
                                        <label>URL</label>
                                        <input type="url" name="link_url" value="<?= htmlspecialchars($link['url']) ?>" required>
                                    </div>
                                    <div class="field">
                                        <label>Description</label>
                                        <textarea name="link_description" rows="2"><?= htmlspecialchars($link['description']) ?></textarea>
                                    </div>

                                    <div class="field">
                                        <label>New image (max 500KB)</label>
                                        <input type="file" name="link_image">
                                    </div>

                                    <?php if (!empty($link['image'])): ?>
                                        <div class="field">
                                            <label>Current image</label>
                                            <img src="../<?= htmlspecialchars($link['image']) ?>" alt="" style="width: 64px; height: 64px; object-fit: cover; border-radius: var(--radius-sm); display: block; margin-bottom: var(--space-2);">
                                            <label style="font-weight: 400; color: var(--color-text-muted); font-size: var(--text-sm);">
                                                <input type="checkbox" name="delete_image" value="1" style="width: auto; margin-right: var(--space-1);"> Remove current image
                                            </label>
                                        </div>
                                    <?php endif; ?>

                                    <div class="row">
                                        <button type="submit" name="update_link" class="btn">Save</button>
                                        <a href="manage_wall.php?wall_id=<?= htmlspecialchars($wall_id) ?>" class="btn btn--ghost">Cancel</a>
                                    </div>
                                </form>
                            </div>
                        <?php else: ?>
                            <div class="link-row" style="cursor: default;">
                                <?php if (!empty($link['image'])): ?>
                                    <span class="link-row__thumb"><img src="../<?= htmlspecialchars($link['image']) ?>" alt=""></span>
                                <?php endif; ?>
                                <span class="link-row__body">
                                    <span class="link-row__title"><?= htmlspecialchars($link['title']) ?></span>
                                    <span class="link-row__url"><?= htmlspecialchars($link['url']) ?></span>
                                    <?php if (!empty($link['description'])): ?>
                                        <span class="link-row__desc"><?= htmlspecialchars($link['description']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="link-row__actions">
                                    <a class="btn btn--secondary btn--sm" href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener noreferrer">Open</a>
                                    <a class="btn btn--ghost btn--sm" href="manage_wall.php?wall_id=<?= htmlspecialchars($wall_id) ?>&action=edit&id=<?= htmlspecialchars($link['id']) ?>">Edit</a>
                                    <form action="manage_wall.php?wall_id=<?= htmlspecialchars($wall_id) ?>" method="post" style="display:inline;" onsubmit="return confirm('Delete this link?');">
                                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= htmlspecialchars($link['id']) ?>">
                                        <button type="submit" class="btn btn--ghost btn--sm" style="color: var(--color-danger);">Delete</button>
                                    </form>
                                </span>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
    <?= theme_picker_html() ?>
</body>
</html>
