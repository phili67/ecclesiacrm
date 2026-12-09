<?php

require_once __DIR__ . '/../src/EcclesiaCRM/utils/QueryParameterUtils.php';

use EcclesiaCRM\Utils\QueryParameterUtils;

function expectSame($expected, $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Unexpected result: ' . var_export($actual, true));
    }
}

$payload = "' OR 1=1 --";
[$sql, $bindings] = QueryParameterUtils::compile(
    "SELECT * FROM person_per WHERE ~searchwhat~ LIKE '%~searchstring~%' AND per_ID = ~id~",
    ['searchwhat' => 'per_Email', 'searchstring' => $payload, 'id' => '42'],
    ['searchwhat' => 'per_Email']
);
expectSame("SELECT * FROM person_per WHERE per_Email LIKE CONCAT('%', ?, '%') AND per_ID = ?", $sql);
expectSame([$payload, '42'], $bindings);

[$sql, $bindings] = QueryParameterUtils::compile(
    "SELECT * FROM person_custom pc WHERE pc.~custom~ LIKE '%~value~%' OR pc.~custom~ = '~value~'",
    ['custom' => 'c1', 'value' => 'O\'Brien'],
    ['custom' => '`c1`']
);
expectSame("SELECT * FROM person_custom pc WHERE pc.`c1` LIKE CONCAT('%', ?, '%') OR pc.`c1` = ?", $sql);
expectSame(["O'Brien", "O'Brien"], $bindings);

[$sql, $bindings] = QueryParameterUtils::compile(
    "SELECT '~missing~' -- ~ignored~\nFROM t",
    ['missing' => 'value']
);
expectSame("SELECT ? -- ~ignored~\nFROM t", $sql);
expectSame(['value'], $bindings);

foreach ([
    ["SELECT ~missing~", []],
    ["SELECT `~field~`", ['field' => 'name']],
    ["SELECT 'x\\~value~'", ['value' => 'name']],
] as [$query, $values]) {
    try {
        QueryParameterUtils::compile($query, $values);
        throw new RuntimeException('Expected an invalid query to be rejected.');
    } catch (InvalidArgumentException $exception) {
    }
}

echo "Query parameter tests passed.\n";
