<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/app/core/functions.php';

$building_id = $_GET['id'] ?? null;
if (!$building_id) {
    header("Location: index.php");
    exit;
}

$building = get_building($building_id);
if (!$building) {
    header("Location: index.php");
    exit;
}

$sides = get_publicly_listable_sides_for_building($building_id);

// If a visitor lands on a building that has no publicly-listable content, treat it
// as "not found" rather than rendering an empty page that telegraphs its existence.
if (empty($sides)) {
    header("Location: index.php");
    exit;
}
$site_title = get_db()['settings']['site_title'] ?? 'Link-Wall-It';

?>
<!DOCTYPE html>
<html lang="en"<?= theme_html_attr() ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($building['name']) ?> &middot; <?= htmlspecialchars($site_title) ?></title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cstyle%3E.bg{fill:%232563eb}.brick{fill:%23ffffff}@media(prefers-color-scheme:dark){.bg{fill:%233b82f6}}%3C/style%3E%3Crect class='bg' width='32' height='32' rx='7'/%3E%3Crect class='brick' x='5' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='6' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='12.5' y='13.5' width='7' height='5' rx='1.5'/%3E%3Crect class='brick' x='21.5' y='13.5' width='5.5' height='5' rx='1.5'/%3E%3Crect class='brick' x='5' y='21' width='10' height='5' rx='1.5'/%3E%3Crect class='brick' x='17' y='21' width='10' height='5' rx='1.5'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
    <div class="container">
        <nav class="breadcrumb">
            <a href="index.php">Home</a>
            <span class="breadcrumb__sep">/</span>
            <?= htmlspecialchars($building['name']) ?>
        </nav>

        <header class="page-header">
            <h1><?= htmlspecialchars($building['name']) ?></h1>
            <p class="page-header__sub"><?= count($sides) ?> <?= count($sides) === 1 ? 'side' : 'sides' ?></p>
        </header>

        <main>
            <?php if (empty($sides)): ?>
                <div class="card">
                    <p class="list__empty">This building has no sides yet.</p>
                </div>
            <?php else: ?>
                <div class="tile-grid">
                    <?php foreach ($sides as $side): ?>
                        <a class="tile" href="side.php?id=<?= htmlspecialchars($side['id']) ?>">
                            <h2 class="tile__title"><?= htmlspecialchars($side['name']) ?></h2>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </main>
    </div>
    <?= theme_picker_html() ?>
</body>
</html>
