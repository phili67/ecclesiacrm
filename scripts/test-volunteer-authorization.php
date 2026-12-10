<?php

namespace Psr\Container {
    interface ContainerInterface {}
}

namespace Slim\Http {
    class ServerRequest
    {
        public function __construct(private array $body = []) {}
        public function getParsedBody(): array { return $this->body; }
    }

    class Response
    {
        public int $status = 200;
        public array $body = [];
        public function withStatus(int $status): self { $this->status = $status; return $this; }
        public function withJson(array $body): self { $this->body = $body; return $this; }
    }
}

namespace EcclesiaCRM {
    class SessionUser
    {
        public static object $user;
        public static function getUser(): object { return self::$user; }
    }

    class VolunteerFixture
    {
        public int $saves = 0;
        public bool $active = false;
        public bool $managers = false;
        public bool $emailExport = false;

        public function __construct(private int $id, private ?int $parentId = null) {}
        public function getId(): int { return $this->id; }
        public function getParentId(): ?int { return $this->parentId; }
        public function isManagers(): bool { return $this->managers; }
        public function setActive($value): void { $this->active = (bool)$value; }
        public function setManagers($value): void { $this->managers = (bool)$value; }
        public function setIncludeInEmailExport($value): void { $this->emailExport = (bool)$value; }
        public function save(): void { $this->saves++; }
    }

    class VolunteerOpportunityQuery
    {
        public static array $opportunities = [];
        public static function create(): self { return new self(); }
        public function findPk($id): ?VolunteerFixture { return self::$opportunities[$id] ?? null; }
        public function findOneById($id): ?VolunteerFixture { return $this->findPk($id); }
    }

    class PersonVolunteerOpportunityQuery
    {
        public static array $memberships = [];
        private ?int $opportunityId = null;
        public static function create(): self { return new self(); }
        public function filterByVolunteerOpportunityId($id): self { $this->opportunityId = (int)$id; return $this; }
        public function findOneByPersonId($personId): ?object
        {
            return self::$memberships[$this->opportunityId . ':' . (int)$personId] ?? null;
        }
    }
}

namespace {
    require_once __DIR__ . '/../src/EcclesiaCRM/Service/VolunteerService.php';
    require_once __DIR__ . '/../src/EcclesiaCRM/APIControllers/VolunteerOpportunityController.php';
    require_once __DIR__ . '/../src/EcclesiaCRM/APIControllers/PeoplePersonController.php';

    function assertVolunteerAuthorization(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    $root = new \EcclesiaCRM\VolunteerFixture(1);
    $managed = new \EcclesiaCRM\VolunteerFixture(2, 1);
    $sibling = new \EcclesiaCRM\VolunteerFixture(3, 1);
    $child = new \EcclesiaCRM\VolunteerFixture(4, 2);
    $managed->managers = true;
    \EcclesiaCRM\VolunteerOpportunityQuery::$opportunities = [
        1 => $root, 2 => $managed, 3 => $sibling, 4 => $child,
    ];
    \EcclesiaCRM\PersonVolunteerOpportunityQuery::$memberships = ['2:42' => new \stdClass()];

    $canManage = static fn(int $id): bool => \EcclesiaCRM\Service\VolunteerService::getHirearchicalManager(42, $id, $id);
    assertVolunteerAuthorization($canManage(2), 'A manager should manage their own opportunity.');
    assertVolunteerAuthorization($canManage(4), 'A manager should manage descendant opportunities.');
    assertVolunteerAuthorization(!$canManage(1), 'A child manager should not manage its parent.');
    assertVolunteerAuthorization(!$canManage(3), 'A manager should not manage a sibling opportunity.');

    $regularUser = new class {
        public function isAdmin(): bool { return false; }
        public function isManageVolunteersEnabled($id = -1): bool { return false; }
        public function isEditRecordsEnabled(): bool { return false; }
    };
    \EcclesiaCRM\SessionUser::$user = $regularUser;
    $volunteerController = (new \ReflectionClass(\EcclesiaCRM\APIControllers\VolunteerOpportunityController::class))->newInstanceWithoutConstructor();
    $peopleController = (new \ReflectionClass(\EcclesiaCRM\APIControllers\PeoplePersonController::class))->newInstanceWithoutConstructor();

    $response = $volunteerController->settingsActiveValue(
        new \Slim\Http\ServerRequest(), new \Slim\Http\Response(), ['volID' => 2, 'value' => 'true']
    );
    assertVolunteerAuthorization($response->status === 403 && $managed->saves === 0, 'Unprivileged active-setting update was not denied.');

    $response = $volunteerController->addPerson(
        new \Slim\Http\ServerRequest(['volID' => 2, 'PersonID' => 42]), new \Slim\Http\Response(), []
    );
    assertVolunteerAuthorization($response->status === 403, 'Unprivileged member addition was not denied.');

    $response = $volunteerController->settingsManagersValue(
        new \Slim\Http\ServerRequest(), new \Slim\Http\Response(), ['volID' => 2, 'value' => 'true']
    );
    assertVolunteerAuthorization($response->status === 403 && $managed->saves === 0, 'Non-admin manager-setting update was not denied.');

    $response = $volunteerController->settingsEmailExportValue(
        new \Slim\Http\ServerRequest(), new \Slim\Http\Response(), ['volID' => 2, 'value' => 'true']
    );
    assertVolunteerAuthorization($response->status === 403 && $managed->saves === 0, 'Unprivileged email-export update was not denied.');

    foreach ([
        ['removeperson', ['volID' => 2, 'PersonID' => 42]],
        ['removePersons', ['volID' => 2, 'Persons' => [42]]],
        ['removeAllMembers', ['volId' => 2]],
    ] as [$method, $body]) {
        $response = $volunteerController->$method(
            new \Slim\Http\ServerRequest($body), new \Slim\Http\Response(), []
        );
        assertVolunteerAuthorization($response->status === 403, 'Unprivileged membership removal was not denied.');
    }

    \EcclesiaCRM\SessionUser::$user = new class {
        public function isAdmin(): bool { return false; }
        public function isManageVolunteersEnabled($id = -1): bool
        {
            return \EcclesiaCRM\Service\VolunteerService::getHirearchicalManager(42, $id, $id);
        }
        public function isEditRecordsEnabled(): bool { return false; }
    };
    $response = $volunteerController->settingsActiveValue(
        new \Slim\Http\ServerRequest(), new \Slim\Http\Response(), ['volID' => 2, 'value' => 'true']
    );
    assertVolunteerAuthorization($response->status === 200 && $managed->active && $managed->saves === 1, 'An opportunity manager should retain active-setting access.');

    $response = $volunteerController->settingsActiveValue(
        new \Slim\Http\ServerRequest(), new \Slim\Http\Response(), ['volID' => 3, 'value' => 'true']
    );
    assertVolunteerAuthorization($response->status === 403 && !$sibling->active, 'A manager should not change a sibling opportunity.');

    \EcclesiaCRM\SessionUser::$user = new class {
        public function isAdmin(): bool { return true; }
        public function isManageVolunteersEnabled($id = -1): bool { return true; }
        public function isEditRecordsEnabled(): bool { return true; }
    };
    $response = $volunteerController->settingsManagersValue(
        new \Slim\Http\ServerRequest(), new \Slim\Http\Response(), ['volID' => 2, 'value' => 'true']
    );
    assertVolunteerAuthorization($response->status === 200 && $managed->managers && $managed->saves === 2, 'An admin should be able to enable volunteer managers.');

    \EcclesiaCRM\SessionUser::$user = $regularUser;
    $response = $peopleController->volunteersAdd(
        new \Slim\Http\ServerRequest(['personId' => 42, 'volID' => 2]), new \Slim\Http\Response(), []
    );
    assertVolunteerAuthorization($response->status === 403, 'Unprivileged person volunteer assignment was not denied.');

    $response = $peopleController->volunteersDelete(
        new \Slim\Http\ServerRequest(['personId' => 42, 'volunteerOpportunityId' => 2]), new \Slim\Http\Response(), []
    );
    assertVolunteerAuthorization($response->status === 403, 'Unprivileged person volunteer removal was not denied.');

    echo "Volunteer authorization tests passed.\n";
}
