<?php

namespace EcclesiaCRM\dto {
    class SystemURLs
    {
        public static string $documentRoot;

        public static function getDocumentRoot(): string
        {
            return self::$documentRoot;
        }
    }
}

namespace {
    require_once __DIR__ . '/../src/EcclesiaCRM/APIControllers/SystemBackupRestoreController.php';

    $root = sys_get_temp_dir() . '/crm-backup-test-' . bin2hex(random_bytes(8));
    $tools = $root . '/tools';
    $fixture = $tools . '/backup.php';
    $result = $root . '/result.json';
    $resultTemp = $root . '/result.tmp';
    mkdir($tools, 0700, true);

    try {
        file_put_contents($fixture, '<?php file_put_contents(' . var_export($resultTemp, true)
            . ', json_encode(["args" => $argv, "password" => stream_get_contents(STDIN)])); rename('
            . var_export($resultTemp, true) . ', ' . var_export($result, true) . ');');
        \EcclesiaCRM\dto\SystemURLs::$documentRoot = $root;
        $controller = (new \ReflectionClass(\EcclesiaCRM\APIControllers\SystemBackupRestoreController::class))->newInstanceWithoutConstructor();
        $input = (object) [
            'iRemote' => '0; echo injected',
            'iArchiveType' => '3',
            'bEncryptBackup' => true,
            'password' => "test='; \$() &\n",
        ];
        $started = (new \ReflectionMethod($controller, 'startBackup'))->invoke($controller, $input);
        for ($i = 0; $i < 100 && !file_exists($result); $i++) {
            usleep(50000);
        }
        if (!$started || !file_exists($result)) {
            throw new \RuntimeException('Backup process did not produce its result.');
        }
        $output = json_decode(file_get_contents($result), true, 512, JSON_THROW_ON_ERROR);
        if ($output['password'] !== $input->password
            || $output['args'][1] !== 'iRemote=' . $input->iRemote
            || $output['args'][2] !== 'iArchiveType=3'
            || $output['args'][3] !== 'bEncryptBackup=true'
            || $output['args'][4] !== 'passwordStdin=true') {
            throw new \RuntimeException('Backup arguments or stdin were altered.');
        }
        echo "Backup process tests passed.\n";
    } finally {
        if (file_exists($result)) {
            unlink($result);
        }
        if (file_exists($resultTemp)) {
            unlink($resultTemp);
        }
        if (file_exists($fixture)) {
            unlink($fixture);
        }
        rmdir($tools);
        rmdir($root);
    }
}
