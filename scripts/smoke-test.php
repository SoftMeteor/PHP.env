<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/env.php';

function printResult(string $label, array $result): void
{
    echo "=== {$label} ===\n";
    echo 'loaded_keys: ' . json_encode($result['loaded_keys'], JSON_UNESCAPED_SLASHES) . "\n";
    echo 'skipped_keys: ' . json_encode($result['skipped_keys'], JSON_UNESCAPED_SLASHES) . "\n";
    echo 'warnings: ' . json_encode($result['warnings'], JSON_UNESCAPED_SLASHES) . "\n\n";
}

$basicPath = dirname(__DIR__) . '/examples/basic.env';
$edgePath = dirname(__DIR__) . '/examples/edge.env';

$resultBasic = ENV::load($basicPath, true);
printResult('basic.env', $resultBasic);

$resultEdge = ENV::load($edgePath, true);
printResult('edge.env', $resultEdge);

echo 'APP_NAME=' . env('APP_NAME', 'missing') . "\n";
echo 'MESSAGE=' . env('MESSAGE', 'missing') . "\n";
echo 'MULTILINE=' . env('MULTILINE', 'missing') . "\n";
