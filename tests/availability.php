<?php

// Run with PHP 8.2+: php tests/availability.php
use WISECP\Modules\Registrars\DomainNameAPI;

class RegistrarModule
{
    public array $config = [];
    public string $error = '';
}

class Cache
{
    public static array $data = [];

    public static function remember($store, $key, $ttl, $load)
    {
        return self::$data[$store][$key] ??= $load();
    }
}

class FakeClient
{
    public array $calls = [];
    public int $failAt = 0;

    public function checkAvailability($domains, $extensions, $period, $command)
    {
        $this->calls[] = $extensions;
        if (count($extensions) > 30 || count($this->calls) === $this->failAt) {
            return ['error' => 'Search failed'];
        }

        return array_map(static fn ($tld) => [
            'TLD' => strtolower(ltrim($tld, '.')),
            'Status' => $tld === 'com' ? 'notavailable' : 'available',
            'IsFee' => $tld === '.COM.TR',
            'Price' => '42.50',
            'Currency' => 'USD',
        ], $extensions);
    }
}

class_alias(FakeClient::class, 'DomainNameApi\DomainNameAPI_PHPLibrary');
require __DIR__ . '/../coremio/modules/Registrars/DomainNameAPI/DomainNameAPI.php';

function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// Skip the WISECP constructor so this test never reads or creates config.php.
$module = (new ReflectionClass(DomainNameAPI::class))->newInstanceWithoutConstructor();
$client = new FakeClient();
(new ReflectionProperty($module, 'dnaClient'))->setValue($module, $client);
$tlds = array_merge(['com'], array_map(fn ($n) => 'tld' . $n, range(2, 30)), ['.COM.TR'],
    array_map(fn ($n) => 'tld' . $n, range(32, 61)));

foreach ([1 => [1], 30 => [30], 31 => [30, 1], 38 => [30, 8], 60 => [30, 30], 61 => [30, 30, 1]] as $size => $expected) {
    $client->calls = [];
    $input = array_slice($tlds, 0, $size);
    $result = $module->check("sample$size", $size === 1 ? 'com' : $input);
    expect(array_map('count', $client->calls) === $expected, "Wrong batch sizes for $size TLDs");
    expect(array_merge(...$client->calls) === $input, 'Changed request order');
    expect(array_keys($result) === $input, 'Changed result keys');
    expect($result['com']['status'] === 'unavailable', 'Lost taken domain');
    if ($size > 30) {
        expect($result['.COM.TR']['premium_price'] === ['amount' => 42.5, 'currency' => 'USD'], 'Lost premium price');
    }
}

$client->calls = [];
$client->failAt = 1;
$input = array_slice($tlds, 0, 38);
$result = $module->check('partial', $input);
expect($result['com']['status'] === 'unknown' && $module->error === 'Search failed', 'Missing failure');
expect($result['.COM.TR']['status'] === 'available', 'Later batch lost');
$result = $module->check('partial', $input);
expect(array_map('count', $client->calls) === [30, 8, 30], 'Only failed batches should be retried');
expect($result['com']['status'] === 'unavailable', 'Retry failed');
echo "Availability checks passed\n";
