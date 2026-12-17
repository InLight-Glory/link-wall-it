<?php
// public/index.php

error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/app/core/functions.php';

$db = get_db();
$settings = $db['settings'] ?? [];
$site_title = $settings['site_title'] ?? 'Link-Wall-It';
$site_description = $settings['site_description'] ?? 'Your personal link wall.';

$buildings = get_publicly_listable_buildings();

?>
<!DOCTYPE html>
<html lang="en"<?= theme_html_attr() ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($site_title) ?></title>
    <meta name="description" content="<?= htmlspecialchars($site_description) ?>">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cstyle%3E.bg{fill:%232563eb}.brick{fill:%23ffffff}@media(prefers-color-scheme:dark){.bg{fill:%233b82f6}}%3C/style%3E%3Crect class='bg' width='32' height='32' rx='7'/%3E%3Crect class='brick' x='5' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='12.5' y='13.5' width='7' height='5' rx='1.5'/%3E%3Crect class='brick' x='21.5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='21' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='21' width='10' height='5' rx='1.5'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
    <div class="container">
        <header class="page-header">
            <h1><?= htmlspecialchars($site_title) ?></h1>
            <p class="page-header__sub"><?= htmlspecialchars($site_description) ?></p>
        </header>

        <main>
            <?php if (empty($buildings)): ?>
                <div class="card">
                    <p class="list__empty">No buildings have been set up yet.</p>
                </div>
            <?php else: ?>
                <div class="tile-grid">
                    <?php foreach ($buildings as $building): ?>
                        <a class="tile" href="building.php?id=<?= htmlspecialchars($building['id']) ?>">
                            <h2 class="tile__title"><?= htmlspecialchars($building['name']) ?></h2>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </main>

        <footer class="app-footer">
            Powered by Link-Wall-It
        </footer>
    </div>
    <?= theme_picker_html() ?>
</body>
</html>
