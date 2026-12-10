<?php

namespace {
    require_once __DIR__ . '/../src/vendor/autoload.php';
}

namespace Slim\Http {
    class ServerRequest
    {
        public function __construct(private array $body) {}
        public function getParsedBody(): array { return $this->body; }
    }

    class Response
    {
        public array $body;
        public function withJson(array $body): self { $this->body = $body; return $this; }
    }
}

namespace EcclesiaCRM {
    class SessionUser
    {
        public static function getUser(): object
        {
            return new class {
                public function isMenuOptionsEnabled(): bool { return true; }
            };
        }
    }

    class GroupQuery
    {
        public static function create(): self { return new self(); }
        public function findOneById($id): object
        {
            return new class {
                public function getName(): string { return 'Test group'; }
            };
        }
    }
}

namespace EcclesiaCRM\dto {
    class SystemConfig
    {
        public static function getValue($name): string { return 'en_US'; }
    }

    class SystemURLs
    {
        public static function getDocumentRoot(): string
        {
            throw new \RuntimeException('Preview should not require shared temporary files.');
        }
    }
}

namespace EcclesiaCRM\Utils {
    class MiscUtils
    {
        public static function FontFromName($name): array { return ['helvetica', '']; }
    }
}

namespace {
    require_once __DIR__ . '/../src/EcclesiaCRM/APIControllers/PeopleGroupController.php';

    chdir(__DIR__ . '/../src/api');
    $_SESSION['bManageGroups'] = false;
    $controller = (new ReflectionClass(\EcclesiaCRM\APIControllers\PeopleGroupController::class))->newInstanceWithoutConstructor();
    $body = [
        'title' => '#000000', 'back' => '#ffffff', 'labelfont' => 'Helvetica',
        'labeltype' => 'Tractor', 'labelfontsize' => 12, 'titleFontSize' => 12,
        'titlePosition' => 'Center', 'imagePosition' => 'Left', 'imageName' => 'sccenter.jpg',
        'groupID' => 1, 'sundaySchoolName' => '', 'sundaySchoolNamePosition' => 'Center',
        'sundaySchoolNameFontSize' => 12, 'useQRCode' => false,
    ];

    foreach (['Tractor', 'Badge'] as $labelType) {
        $body['labeltype'] = $labelType;
        ob_start();
        $response = $controller->renderBadge(new \Slim\Http\ServerRequest($body), new \Slim\Http\Response(), []);
        $extraOutput = ob_get_clean();
        if ($extraOutput !== '') {
            throw new RuntimeException('Unexpected output before the badge preview response.');
        }
        $prefix = 'data:image/jpg;base64,';
        $data = $response->body['imgData'] ?? '';
        $image = str_starts_with($data, $prefix) ? base64_decode(substr($data, strlen($prefix)), true) : false;
        $info = $image === false ? false : getimagesizefromstring($image);
        if (($response->body['success'] ?? false) !== true || $info === false || $info[2] !== IMAGETYPE_JPEG) {
            throw new RuntimeException('Invalid group badge preview for ' . $labelType);
        }
    }
    echo "Group badge preview tests passed.\n";
}
