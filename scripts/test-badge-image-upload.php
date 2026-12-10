<?php

use EcclesiaCRM\Utils\DocumentSecurityUtils;

require_once __DIR__ . '/../src/EcclesiaCRM/utils/DocumentSecurityUtils.php';

if (PHP_SAPI === 'cli-server') {
    try {
        $name = DocumentSecurityUtils::storeBadgeBackground($_FILES['image'] ?? [], getenv('BADGE_TEST_DIR'));
        echo json_encode(['name' => $name], JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException $exception) {
        http_response_code(400);
        echo json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
    }
    return;
}

function uploadBadgeFixture(string $url, string $name, string $content, string $mime): array
{
    $boundary = 'badge-' . bin2hex(random_bytes(12));
    $body = "--$boundary\r\n"
        . "Content-Disposition: form-data; name=\"image\"; filename=\"$name\"\r\n"
        . "Content-Type: $mime\r\n\r\n"
        . $content . "\r\n--$boundary--\r\n";
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: multipart/form-data; boundary=$boundary\r\n",
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $response = file_get_contents($url, false, $context);
    if ($response === false) {
        throw new RuntimeException('Badge upload test request failed.');
    }
    return json_decode($response, true, 512, JSON_THROW_ON_ERROR);
}

$directory = sys_get_temp_dir() . '/crm-badge-test-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Could not create badge test directory.');
}
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    rmdir($directory);
    throw new RuntimeException("Could not reserve test port: $error");
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$process = proc_open([PHP_BINARY, '-S', $address, __FILE__], [
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
], $pipes, null, ['BADGE_TEST_DIR' => $directory]);
if (!is_resource($process)) {
    rmdir($directory);
    throw new RuntimeException('Could not start badge upload test server.');
}

$stored = [];
try {
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $client = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($client !== false) {
            fclose($client);
            $ready = true;
            break;
        }
        usleep(20000);
    }
    if (!$ready) {
        throw new RuntimeException('Badge upload test server did not start.');
    }

    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);
    $png = ob_get_clean();
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();
    $url = 'http://' . $address . '/';

    foreach ([['badge.png', $png, 'image/png'], ['badge.jpeg', $jpeg, 'image/jpeg']] as [$name, $content, $mime]) {
        $result = uploadBadgeFixture($url, $name, $content, $mime);
        if (!isset($result['name'])) {
            throw new RuntimeException('Valid image was rejected: ' . json_encode($result));
        }
        $stored[] = $directory . '/' . $result['name'];
        if (!is_file(end($stored)) || getimagesize(end($stored)) === false) {
            throw new RuntimeException('Stored image is invalid.');
        }
    }

    $result = uploadBadgeFixture($url, 'badge.png', $png, 'application/octet-stream');
    if (!isset($result['name'])) {
        throw new RuntimeException('Valid image with an unexpected client MIME type was rejected.');
    }
    $stored[] = $directory . '/' . $result['name'];
    if (count(array_unique($stored)) !== count($stored) || !is_file(end($stored))) {
        throw new RuntimeException('A repeated upload overwrote an existing image.');
    }

    $result = uploadBadgeFixture($url, 'shell.php', '<?php echo 123; ?>', 'image/png');
    if (!isset($result['error'])) {
        throw new RuntimeException('Executable upload was accepted.');
    }
    $result = uploadBadgeFixture($url, 'fake.png', '<?php echo 123; ?>', 'image/png');
    if (!isset($result['error'])) {
        throw new RuntimeException('Falsified image was accepted.');
    }
    $result = uploadBadgeFixture($url, 'wrong.jpg', $png, 'image/jpeg');
    if (!isset($result['error'])) {
        throw new RuntimeException('Mismatched image extension was accepted.');
    }

    $marker = 'badge-upload-test-trailing-data';
    $result = uploadBadgeFixture($url, 'shell.php.png', $png . $marker, 'image/png');
    if (!isset($result['name'])) {
        throw new RuntimeException('Valid PNG with trailing data was rejected.');
    }
    $stored[] = $directory . '/' . $result['name'];
    if (!preg_match('/^[A-Za-z0-9_-]+\.png$/', $result['name'])
        || str_contains(file_get_contents(end($stored)), $marker)) {
        throw new RuntimeException('Stored image name or content is unsafe.');
    }
    try {
        DocumentSecurityUtils::storeBadgeBackground([
            'name' => 'badge.jpg',
            'tmp_name' => __DIR__ . '/../src/Images/background/sccenter.jpg',
            'error' => UPLOAD_ERR_OK,
        ], $directory);
        throw new RuntimeException('A non-uploaded file was accepted.');
    } catch (InvalidArgumentException $exception) {
    }
    echo "Badge image upload tests passed.\n";
} finally {
    proc_terminate($process);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    proc_close($process);
    foreach ($stored as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
}
