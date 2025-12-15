<?php
declare(strict_types=1);

$databaseDir = __DIR__ . '/data';
$databasePath = $databaseDir . '/database.sqlite';
$audioDir = __DIR__ . '/uploads/audio';
$coverDir = __DIR__ . '/uploads/covers';

foreach ([$databaseDir, $audioDir, $coverDir] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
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
        audio_path TEXT,
        cover_path TEXT,
        duration_seconds INTEGER,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )'
);

function ensureColumnExists(PDO $pdo, string $table, string $column, string $definition): void
{
    $info = $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
    $hasColumn = array_filter($info, static fn($row) => $row['name'] === $column);
    if (!$hasColumn) {
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
}

ensureColumnExists($pdo, 'compositions', 'audio_path', 'TEXT');
ensureColumnExists($pdo, 'compositions', 'cover_path', 'TEXT');
ensureColumnExists($pdo, 'compositions', 'duration_seconds', 'INTEGER');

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

function deleteStoredFile(?string $relativePath): void
{
    if (!$relativePath) {
        return;
    }
    $fullPath = __DIR__ . '/' . ltrim($relativePath, '/');
    if (str_starts_with(realpath(dirname($fullPath)) ?: '', realpath(__DIR__) ?: '') && is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function saveUploadedFile(
    string $field,
    array $allowedMime,
    int $maxSizeBytes,
    string $targetDir,
    string $publicPrefix,
    array &$errors,
    ?int $maxImageSizePx = null
): ?string {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $file = $_FILES[$field];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = match ($file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Файл превышает допустимый размер.',
            UPLOAD_ERR_PARTIAL => 'Файл загружен частично, попробуйте ещё раз.',
            UPLOAD_ERR_NO_TMP_DIR => 'Не найдена временная директория на сервере.',
            UPLOAD_ERR_CANT_WRITE => 'Нет прав на запись файла на сервер.',
            UPLOAD_ERR_EXTENSION => 'Загрузка остановлена расширением PHP.',
            default => 'Ошибка загрузки файла.',
        };
        return null;
    }
    if ($file['size'] > $maxSizeBytes) {
        $errors[] = 'Файл слишком большой.';
        return null;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : null;
    if ($finfo) {
        finfo_close($finfo);
    }
    if ($mime === false || !in_array($mime, $allowedMime, true)) {
        $errors[] = 'Недопустимый тип файла.';
        return null;
    }

    if ($maxImageSizePx && str_starts_with($mime, 'image/')) {
        // Проверка размеров отключена по запросу (maxImageSizePx не передаем).
    }

    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $extension = $extension ? '.' . $extension : '';
    $safeName = bin2hex(random_bytes(6)) . $extension;
    $targetPath = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $safeName;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        $errors[] = 'Не удалось сохранить файл.';
        return null;
    }

    return rtrim($publicPrefix, '/\\') . '/' . $safeName;
}

function extractMp3DurationSeconds(string $path): ?int
{
    $handle = @fopen($path, 'rb');
    if (!$handle) {
        return null;
    }
    // Skip ID3v2 header if present
    $header = fread($handle, 10);
    if (strlen($header) === 10 && substr($header, 0, 3) === 'ID3') {
        $size = (
            (ord($header[6]) & 0x7f) << 21 |
            (ord($header[7]) & 0x7f) << 14 |
            (ord($header[8]) & 0x7f) << 7 |
            (ord($header[9]) & 0x7f)
        );
        fseek($handle, 10 + $size);
    } else {
        fseek($handle, 0);
    }

    $frameHeader = fread($handle, 4);
    fclose($handle);
    if (strlen($frameHeader) !== 4) {
        return null;
    }

    $bytes = array_map('ord', str_split($frameHeader));
    $bitrateIndex = ($bytes[2] >> 4) & 0x0F;
    $versionBits = ($bytes[1] >> 3) & 0x03;
    $layerBits = ($bytes[1] >> 1) & 0x03;
    $bitrateTable = [
        // version => layer => [bitrates]
        3 => [ // MPEG1
            3 => [0,32,64,96,128,160,192,224,256,288,320,352,384,416,448],
            2 => [0,32,48,56,64,80,96,112,128,160,192,224,256,320,384],
            1 => [0,32,40,48,56,64,80,96,112,128,160,192,224,256,320],
        ],
        2 => [ // MPEG2
            3 => [0,32,48,56,64,80,96,112,128,144,160,176,192,224,256],
            2 => [0,8,16,24,32,40,48,56,64,80,96,112,128,144,160],
            1 => [0,8,16,24,32,40,48,56,64,80,96,112,128,144,160],
        ],
        0 => [ // MPEG2.5 treated like MPEG2
            3 => [0,32,48,56,64,80,96,112,128,144,160,176,192,224,256],
            2 => [0,8,16,24,32,40,48,56,64,80,96,112,128,144,160],
            1 => [0,8,16,24,32,40,48,56,64,80,96,112,128,144,160],
        ],
    ];

    if (!isset($bitrateTable[$versionBits][$layerBits][$bitrateIndex])) {
        return null;
    }

    $bitrate = $bitrateTable[$versionBits][$layerBits][$bitrateIndex] ?? 0;
    if ($bitrate === 0) {
        return null;
    }

    $filesize = filesize($path);
    if ($filesize <= 0) {
        return null;
    }

    return (int) round(($filesize * 8) / ($bitrate * 1000));
}

function formatDuration(?int $seconds): string
{
    if ($seconds === null || $seconds <= 0) {
        return '—';
    }
    $minutes = intdiv($seconds, 60);
    $sec = $seconds % 60;
    return sprintf('%d:%02d', $minutes, $sec);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = $_POST['id'] ?? '';
    $title = trim($_POST['title'] ?? '');
    $artist = trim($_POST['artist'] ?? '');
    $genre = trim($_POST['genre'] ?? '');
    $releaseYear = normalizeInt($_POST['release_year'] ?? null);
    $description = trim($_POST['description'] ?? '');

    $existingCompositionForUpdate = null;
    if ($id !== '') {
        $stmt = $pdo->prepare('SELECT * FROM compositions WHERE id = :id');
        $stmt->execute([':id' => (int) $id]);
        $existingCompositionForUpdate = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $audioPath = null;
    $coverPath = null;
    $durationSeconds = null;

    if ($title === '') {
        $errors[] = 'Название обязательно.';
    }
    if ($artist === '') {
        $errors[] = 'Исполнитель обязателен.';
    }
    if (($releaseYear === null) && ($_POST['release_year'] ?? '') !== '') {
        $errors[] = 'Год релиза должен быть числом.';
    }

    $audioPath = saveUploadedFile(
        'audio_file',
        ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg', 'audio/mpeg3'],
    50 * 1024 * 1024,
        $audioDir,
        'uploads/audio',
    $errors
    );

    if ($audioPath) {
        $durationSeconds = extractMp3DurationSeconds(__DIR__ . '/' . $audioPath);
        if ($durationSeconds === null) {
            $errors[] = 'Не удалось считать длительность MP3.';
        }
    }

    $coverPath = saveUploadedFile(
        'cover_file',
        ['image/jpeg', 'image/png', 'image/webp'],
    20 * 1024 * 1024,
        $coverDir,
        'uploads/covers',
    $errors,
    null
    );

    if (!$errors) {
        $audioToStore = $audioPath ?? ($existingCompositionForUpdate['audio_path'] ?? null);
        $coverToStore = $coverPath ?? ($existingCompositionForUpdate['cover_path'] ?? null);
        $durationToStore = $durationSeconds ?? ($existingCompositionForUpdate['duration_seconds'] ?? null);

        if ($id !== '') {
            $stmt = $pdo->prepare('UPDATE compositions SET title = :title, artist = :artist, genre = :genre, release_year = :release_year, description = :description, audio_path = :audio_path, cover_path = :cover_path, duration_seconds = :duration_seconds WHERE id = :id');
            $stmt->execute([
                ':title' => $title,
                ':artist' => $artist,
                ':genre' => $genre,
                ':release_year' => $releaseYear,
                ':description' => $description,
                ':audio_path' => $audioToStore,
                ':cover_path' => $coverToStore,
                ':duration_seconds' => $durationToStore,
                ':id' => (int) $id,
            ]);

            if ($audioPath && ($existingCompositionForUpdate['audio_path'] ?? null) && $existingCompositionForUpdate['audio_path'] !== $audioPath) {
                deleteStoredFile($existingCompositionForUpdate['audio_path']);
            }
            if ($coverPath && ($existingCompositionForUpdate['cover_path'] ?? null) && $existingCompositionForUpdate['cover_path'] !== $coverPath) {
                deleteStoredFile($existingCompositionForUpdate['cover_path']);
            }

            header('Location: index.php?success=' . urlencode('Композиция обновлена'));
        } else {
            $stmt = $pdo->prepare('INSERT INTO compositions (title, artist, genre, release_year, description, audio_path, cover_path, duration_seconds) VALUES (:title, :artist, :genre, :release_year, :description, :audio_path, :cover_path, :duration_seconds)');
            $stmt->execute([
                ':title' => $title,
                ':artist' => $artist,
                ':genre' => $genre,
                ':release_year' => $releaseYear,
                ':description' => $description,
                ':audio_path' => $audioToStore,
                ':cover_path' => $coverToStore,
                ':duration_seconds' => $durationToStore,
            ]);
            header('Location: index.php?success=' . urlencode('Композиция добавлена'));
        }
        exit;
    }
}

if (isset($_GET['delete'])) {
    $deleteId = normalizeInt($_GET['delete']);
    if ($deleteId !== null) {
        $stmt = $pdo->prepare('SELECT audio_path, cover_path FROM compositions WHERE id = :id');
        $stmt->execute([':id' => $deleteId]);
        $toDelete = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $stmt = $pdo->prepare('DELETE FROM compositions WHERE id = :id');
        $stmt->execute([':id' => $deleteId]);

        if ($toDelete) {
            deleteStoredFile($toDelete['audio_path'] ?? null);
            deleteStoredFile($toDelete['cover_path'] ?? null);
        }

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

$sort = $_GET['sort'] ?? 'created';
$allowedSort = ['created', 'year', 'artist', 'title', 'duration'];
if (!in_array($sort, $allowedSort, true)) {
    $sort = 'created';
}

$orderBy = match ($sort) {
    'year' => 'release_year IS NULL, release_year DESC, title COLLATE NOCASE ASC, id DESC',
    'artist' => 'artist COLLATE NOCASE ASC, title COLLATE NOCASE ASC, id DESC',
    'title' => 'title COLLATE NOCASE ASC, artist COLLATE NOCASE ASC, id DESC',
    'duration' => 'duration_seconds IS NULL, duration_seconds ASC, created_at DESC, id DESC',
    default => 'created_at DESC, id DESC',
};

$compositions = $pdo
    ->query('SELECT * FROM compositions ORDER BY ' . $orderBy)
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
            <form method="POST" class="form-grid" enctype="multipart/form-data">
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
                <label>
                    <span>MP3-файл</span>
                    <input type="file" name="audio_file" accept=".mp3,audio/mpeg">
                    <small class="muted"><?= $editingComposition && $editingComposition['audio_path'] ? 'Текущий файл сохранится, если не выбирать новый.' : 'До 50 МБ, формат MP3.' ?></small>
                    <?php if ($editingComposition && $editingComposition['audio_path']): ?>
                        <a class="ghost ghost--tiny" href="<?= sanitize($editingComposition['audio_path']) ?>" target="_blank" rel="noopener">Слушать текущий</a>
                    <?php endif; ?>
                </label>
                <label>
                    <span>Обложка</span>
                    <input type="file" name="cover_file" accept="image/png,image/jpeg,image/webp">
                    <small class="muted"><?= $editingComposition && $editingComposition['cover_path'] ? 'Старая обложка останется, если не выбирать новую.' : 'PNG/JPEG/WebP, до 20 МБ.' ?></small>
                    <?php if ($editingComposition && $editingComposition['cover_path']): ?>
                        <div class="cover-preview">
                            <img src="<?= sanitize($editingComposition['cover_path']) ?>" alt="Обложка" class="cover-thumb">
                        </div>
                    <?php endif; ?>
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
                <div class="card__header-actions">
                    <span class="pill"><?= count($compositions) ?> шт.</span>
                    <form method="GET" class="sort">
                        <label>
                            <span class="muted">Сортировка</span>
                            <select name="sort" onchange="this.form.submit()">
                                <option value="created" <?= $sort === 'created' ? 'selected' : '' ?>>По дате добавления</option>
                                <option value="year" <?= $sort === 'year' ? 'selected' : '' ?>>По году релиза</option>
                                <option value="artist" <?= $sort === 'artist' ? 'selected' : '' ?>>По исполнителю (А–Я)</option>
                                <option value="title" <?= $sort === 'title' ? 'selected' : '' ?>>По названию трека (А–Я)</option>
                                <option value="duration" <?= $sort === 'duration' ? 'selected' : '' ?>>По длительности</option>
                            </select>
                        </label>
                    </form>
                </div>
            </div>
            <?php if (!$compositions): ?>
                <p class="muted">Пока пусто — добавьте первую композицию.</p>
            <?php else: ?>
                <div class="table">
                    <div class="table__header">
                        <span>Обложка</span>
                        <span>Название и описание</span>
                        <span>Исполнитель</span>
                        <span>Жанр / Год</span>
                        <span>Длительность</span>
                        <span class="right">Действия</span>
                    </div>
                    <?php foreach ($compositions as $composition): ?>
                        <div class="table__row">
                            <span>
                                <?php if (!empty($composition['cover_path'])): ?>
                                    <img src="<?= sanitize($composition['cover_path']) ?>" alt="Обложка" class="cover-thumb">
                                <?php else: ?>
                                    <div class="cover-thumb cover-thumb--placeholder">Нет</div>
                                <?php endif; ?>
                            </span>
                            <span class="title">
                                <?= sanitize($composition['title']) ?>
                                <?php if (!empty($composition['description'])): ?>
                                    <div class="muted description"><?= sanitize($composition['description']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($composition['audio_path'])): ?>
                                    <div class="audio-link"><a class="ghost ghost--tiny" href="<?= sanitize($composition['audio_path']) ?>" target="_blank" rel="noopener">Слушать</a></div>
                                <?php endif; ?>
                            </span>
                            <span><?= sanitize($composition['artist']) ?></span>
                            <span><?= sanitize(trim(($composition['genre'] ?? '') . ' ' . ($composition['release_year'] ?? ''))) ?></span>
                            <span><?= formatDuration($composition['duration_seconds'] ?? null) ?></span>
                            <span class="right actions">
                                <a class="ghost" href="index.php?edit=<?= (int) $composition['id'] ?>&sort=<?= urlencode($sort) ?>">Редактировать</a>
                                <a class="danger" href="index.php?delete=<?= (int) $composition['id'] ?>&sort=<?= urlencode($sort) ?>" onclick="return confirm('Удалить композицию?');">Удалить</a>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>

