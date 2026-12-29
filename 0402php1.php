<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

function jsonFail(int $code, string $error): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

function rmdirRecursive(string $dir): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    if ($items === false) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            rmdirRecursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function dirSizeBytes(string $dir): array {
    $size = 0;
    $parts = 0;
    $items = @scandir($dir);
    if ($items === false) return [0, 0];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        if (is_file($path)) {
            $size += (int)@filesize($path);
            if (preg_match('/^part_\d+\.bin$/', $item)) $parts++;
        }
    }
    return [$size, $parts];
}

function safeName(string $name): string {
    $base = basename($name);
    if ($base === '' || $base === '.' || $base === '..' || preg_match('/[\/\\\\]/', $name)) {
        return '';
    }
    return preg_match('/^[a-zA-Z0-9._-]+$/', $base) ? $base : '';
}

$home = getenv('HOME') ?: '/data/data/com.termux/files/home';
$chunkRoot = rtrim($home, '/') . '/tmp/chunks';
$finalDir  = __DIR__ . '/uploads';

if (!is_dir($chunkRoot) && !mkdir($chunkRoot, 0700, true)) {
    jsonFail(500, 'cannot create chunkRoot');
}
if (!is_dir($finalDir) && !mkdir($finalDir, 0775, true)) {
    jsonFail(500, 'cannot create uploads dir');
}

$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'upload');

if ($action === 'list_dirs') {
    $uploads = [];
    foreach (@scandir($finalDir) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $finalDir . '/' . $item;
        if (is_file($path)) {
            $uploads[] = [
                'name' => $item,
                'sizeBytes' => (int)@filesize($path),
            ];
        }
    }
    usort($uploads, fn($a, $b) => strcmp($a['name'], $b['name']));

    $temp = [];
    foreach (@scandir($chunkRoot) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $chunkRoot . '/' . $item;
        if (is_dir($path)) {
            [$size, $parts] = dirSizeBytes($path);
            $temp[] = [
                'name' => $item,
                'sizeBytes' => $size,
                'parts' => $parts,
            ];
        }
    }
    usort($temp, fn($a, $b) => strcmp($a['name'], $b['name']));

    echo json_encode([
        'ok' => true,
        'uploads' => $uploads,
        'temp' => $temp,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'delete_item') {
    $target = (string)($_POST['target'] ?? '');
    $nameRaw = (string)($_POST['name'] ?? '');

    if ($target === 'uploads') {
        if ($nameRaw === '') {
            foreach (@scandir($finalDir) ?: [] as $item) {
                if ($item === '.' || $item === '..') continue;
                $path = $finalDir . '/' . $item;
                if (is_file($path)) @unlink($path);
            }
            echo json_encode(['ok' => true, 'deletedAll' => 'uploads'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $name = safeName($nameRaw);
        if ($name === '') jsonFail(400, 'invalid filename');
        $path = $finalDir . '/' . $name;
        if (is_file($path) && !@unlink($path)) jsonFail(500, 'cannot delete file');
        echo json_encode(['ok' => true, 'deleted' => $name], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($target === 'temp') {
        if ($nameRaw === '') {
            foreach (@scandir($chunkRoot) ?: [] as $item) {
                if ($item === '.' || $item === '..') continue;
                $path = $chunkRoot . '/' . $item;
                if (is_dir($path)) rmdirRecursive($path);
            }
            echo json_encode(['ok' => true, 'deletedAll' => 'temp'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '', $nameRaw) ?? '';
        if ($name === '' || $name !== $nameRaw) jsonFail(400, 'invalid temp id');
        $path = $chunkRoot . '/' . $name;
        if (is_dir($path)) rmdirRecursive($path);
        echo json_encode(['ok' => true, 'deleted' => $name], JSON_UNESCAPED_UNICODE);
        exit;
    }

    jsonFail(400, 'invalid delete target');
}

$uploadIdRaw = (string)($_POST['uploadId'] ?? $_GET['uploadId'] ?? '');
$uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', $uploadIdRaw) ?? '';

if ($uploadId === '' || strlen($uploadId) > 80) {
    jsonFail(400, 'invalid uploadId');
}

$sessionDir = $chunkRoot . '/' . $uploadId;

if ($action === 'abort') {
    rmdirRecursive($sessionDir);
    echo json_encode(['ok' => true, 'aborted' => $uploadId], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!is_dir($sessionDir) && !mkdir($sessionDir, 0700, true)) {
    jsonFail(500, 'cannot create sessionDir');
}

if ($action === 'status') {
    $parts = [];
    foreach (glob($sessionDir . '/part_*.bin') ?: [] as $path) {
        if (preg_match('/part_(\d+)\.bin$/', basename($path), $m)) {
            $parts[] = (int)$m[1];
        }
    }
    sort($parts);
    echo json_encode([
        'ok' => true,
        'uploadId' => $uploadId,
        'uploadedParts' => $parts,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'upload') {
    $index = isset($_POST['index']) ? (int)$_POST['index'] : -1;
    if ($index < 0 || !isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
        jsonFail(400, 'missing or broken chunk');
    }

    $target = sprintf('%s/part_%05d.bin', $sessionDir, $index);
    $tmp = $target . '.tmp.' . bin2hex(random_bytes(4));

    if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $tmp)) {
        jsonFail(500, 'move_uploaded_file failed');
    }

    $expectedSha = strtolower(trim((string)($_POST['chunkSha256'] ?? '')));
    if ($expectedSha !== '') {
        $actualSha = strtolower(hash_file('sha256', $tmp) ?: '');
        if (!hash_equals($expectedSha, $actualSha)) {
            @unlink($tmp);
            jsonFail(409, 'chunk sha256 mismatch');
        }
    }

    if (!rename($tmp, $target)) {
        @unlink($tmp);
        jsonFail(500, 'rename chunk failed');
    }

    echo json_encode(['ok' => true, 'index' => $index], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'merge') {
    $total = (int)($_POST['total'] ?? 0);
    $expectedSize = (int)($_POST['expectedSize'] ?? -1);
    $rawName = basename((string)($_POST['filename'] ?? 'file.bin'));
    $filename = preg_replace('/[^\w.\-]/', '_', $rawName) ?: 'file.bin';
    $expectedFileSha = strtolower(trim((string)($_POST['fileSha256'] ?? '')));

    if ($total <= 0) {
        jsonFail(400, 'invalid total');
    }

    $outPath = $finalDir . '/' . $filename;
    $tmpOut  = $outPath . '.merging.' . bin2hex(random_bytes(4));

    $out = fopen($tmpOut, 'wb');
    if ($out === false) {
        jsonFail(500, 'cannot open merging file');
    }

    for ($i = 0; $i < $total; $i++) {
        $partPath = sprintf('%s/part_%05d.bin', $sessionDir, $i);
        if (!is_file($partPath)) {
            fclose($out);
            @unlink($tmpOut);
            jsonFail(409, "missing part $i");
        }
        $in = fopen($partPath, 'rb');
        if ($in === false) {
            fclose($out);
            @unlink($tmpOut);
            jsonFail(500, "cannot open part $i");
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
    }
    fclose($out);

    $actualSize = filesize($tmpOut);
    if ($actualSize === false || ($expectedSize >= 0 && $actualSize !== $expectedSize)) {
        @unlink($tmpOut);
        jsonFail(422, 'merged file size mismatch');
    }

    if ($expectedFileSha !== '') {
        $actualFileSha = strtolower(hash_file('sha256', $tmpOut) ?: '');
        if (!hash_equals($expectedFileSha, $actualFileSha)) {
            @unlink($tmpOut);
            jsonFail(422, 'final sha256 mismatch');
        }
    }

    if (!rename($tmpOut, $outPath)) {
        @unlink($tmpOut);
        jsonFail(500, 'final rename failed');
    }

    rmdirRecursive($sessionDir);

    echo json_encode([
        'ok' => true,
        'savedAs' => 'uploads/' . $filename,
        'sizeBytes' => $actualSize,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

jsonFail(400, 'unknown action');