<?php
declare(strict_types=1);

$databaseDir = __DIR__ . '/data';
$databasePath = $databaseDir . '/database.sqlite';

if (!is_dir($databaseDir)) {
    mkdir($databaseDir, 0755, true);
}

$pdo = new PDO('sqlite:' . $databasePath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS compositions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        artist TEXT NOT NULL,
        genre TEXT,
        release_year INTEGER,
        description TEXT,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);

$errors = [];
$successMessage = $_GET['success'] ?? '';

function sanitize(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalizeInt(?string $value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) !== false
        ? (int) $value
        : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = $_POST['id'] ?? '';
    $title = trim($_POST['title'] ?? '');
    $artist = trim($_POST['artist'] ?? '');
    $genre = trim($_POST['genre'] ?? '');
    $releaseYear = normalizeInt($_POST['release_year'] ?? null);
    $description = trim($_POST['description'] ?? '');

    if ($title === '') {
        $errors[] = 'Название обязательно.';
    }
    if ($artist === '') {
        $errors[] = 'Исполнитель обязателен.';
    }
    if (($releaseYear === null) && ($_POST['release_year'] ?? '') !== '') {
        $errors[] = 'Год релиза должен быть числом.';
    }

    if (!$errors) {
        if ($id !== '') {
            $stmt = $pdo->prepare('UPDATE compositions SET title = :title, artist = :artist, genre = :genre, release_year = :release_year, description = :description WHERE id = :id');
            $stmt->execute([
                ':title' => $title,
                ':artist' => $artist,
                ':genre' => $genre,
                ':release_year' => $releaseYear,
                ':description' => $description,
                ':id' => (int) $id,
            ]);
            header('Location: index.php?success=' . urlencode('Композиция обновлена'));
        } else {
            $stmt = $pdo->prepare('INSERT INTO compositions (title, artist, genre, release_year, description) VALUES (:title, :artist, :genre, :release_year, :description)');
            $stmt->execute([
                ':title' => $title,
                ':artist' => $artist,
                ':genre' => $genre,
                ':release_year' => $releaseYear,
                ':description' => $description,
            ]);
            header('Location: index.php?success=' . urlencode('Композиция добавлена'));
        }
        exit;
    }
}

if (isset($_GET['delete'])) {
    $deleteId = normalizeInt($_GET['delete']);
    if ($deleteId !== null) {
        $stmt = $pdo->prepare('DELETE FROM compositions WHERE id = :id');
        $stmt->execute([':id' => $deleteId]);
        header('Location: index.php?success=' . urlencode('Композиция удалена'));
        exit;
    }
}

$editingId = normalizeInt($_GET['edit'] ?? null);
$editingComposition = null;

if ($editingId !== null) {
    $stmt = $pdo->prepare('SELECT * FROM compositions WHERE id = :id');
    $stmt->execute([':id' => $editingId]);
    $editingComposition = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$compositions = $pdo
    ->query('SELECT * FROM compositions ORDER BY created_at DESC, id DESC')
    ->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Музыкальные композиции — CRUD</title>
    <link rel="stylesheet" href="styles.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
</head>
<body>
    <div class="background"></div>
    <header class="hero">
        <div class="hero__content">
            <h1>Музыкальные композиции</h1>
        </div>
    </header>

    <main class="container">
        <?php if ($successMessage): ?>
            <div class="alert alert--success">
                <?= sanitize($successMessage) ?>
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="alert alert--error">
                <?php foreach ($errors as $error): ?>
                    <div><?= sanitize($error) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <section class="card">
            <div class="card__header">
                <div>
                    <p class="eyebrow">Форма</p>
                    <h2><?= $editingComposition ? 'Редактировать композицию' : 'Добавить новую композицию' ?></h2>
                </div>
                <?php if ($editingComposition): ?>
                    <a class="ghost" href="index.php">Сбросить</a>
                <?php endif; ?>
            </div>
            <form method="POST" class="form-grid">
                <?php if ($editingComposition): ?>
                    <input type="hidden" name="id" value="<?= (int) $editingComposition['id'] ?>">
                <?php endif; ?>
                <label>
                    <span>Название *</span>
                    <input type="text" name="title" required maxlength="255"
                        value="<?= sanitize($editingComposition['title'] ?? ($_POST['title'] ?? '')) ?>">
                </label>
                <label>
                    <span>Исполнитель *</span>
                    <input type="text" name="artist" required maxlength="255"
                        value="<?= sanitize($editingComposition['artist'] ?? ($_POST['artist'] ?? '')) ?>">
                </label>
                <label>
                    <span>Жанр</span>
                    <input type="text" name="genre" maxlength="120"
                        value="<?= sanitize($editingComposition['genre'] ?? ($_POST['genre'] ?? '')) ?>">
                </label>
                <label>
                    <span>Год релиза</span>
                    <input type="number" name="release_year" min="0" max="9999"
                        value="<?= sanitize((string) ($editingComposition['release_year'] ?? ($_POST['release_year'] ?? ''))) ?>">
                </label>
                <label class="full">
                    <span>Описание</span>
                    <textarea name="description" rows="3" maxlength="2000"><?= sanitize($editingComposition['description'] ?? ($_POST['description'] ?? '')) ?></textarea>
                </label>
                <div class="form-actions">
                    <button type="submit" class="primary"><?= $editingComposition ? 'Сохранить' : 'Добавить' ?></button>
                    <a class="ghost" href="#list">К списку</a>
                </div>
            </form>
        </section>

        <section class="card" id="list">
            <div class="card__header">
                <div>
                    <p class="eyebrow">Список</p>
                    <h2>Все композиции</h2>
                </div>
                <span class="pill"><?= count($compositions) ?> шт.</span>
            </div>
            <?php if (!$compositions): ?>
                <p class="muted">Пока пусто — добавьте первую композицию.</p>
            <?php else: ?>
                <div class="table">
                    <div class="table__header">
                        <span>Название</span>
                        <span>Исполнитель</span>
                        <span>Жанр / Год</span>
                        <span>Описание</span>
                        <span class="right">Действия</span>
                    </div>
                    <?php foreach ($compositions as $composition): ?>
                        <div class="table__row">
                            <span class="title"><?= sanitize($composition['title']) ?></span>
                            <span><?= sanitize($composition['artist']) ?></span>
                            <span><?= sanitize(trim(($composition['genre'] ?? '') . ' ' . ($composition['release_year'] ?? ''))) ?></span>
                            <span class="muted description"><?= sanitize($composition['description'] ?? '') ?></span>
                            <span class="right actions">
                                <a class="ghost" href="index.php?edit=<?= (int) $composition['id'] ?>">Редактировать</a>
                                <a class="danger" href="index.php?delete=<?= (int) $composition['id'] ?>" onclick="return confirm('Удалить композицию?');">Удалить</a>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>

