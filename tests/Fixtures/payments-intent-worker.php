<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Jojeringnax\Airwallex\Client as Sdk;
use Jojeringnax\Airwallex\Credentials;
use Jojeringnax\Airwallex\Environment;
use Jojeringnax\AirwallexLaravel\Exception\AmbiguousOperationException;
use Jojeringnax\AirwallexLaravel\Exception\ConflictException;
use Jojeringnax\AirwallexLaravel\Payments\Client;
use Jojeringnax\AirwallexLaravel\Payments\Context;
use Jojeringnax\AirwallexLaravel\Payments\Intents;
use Jojeringnax\AirwallexLaravel\Payments\Models\Customer;
use Jojeringnax\AirwallexLaravel\Tests\Support\FakeHttpClient;
use Jojeringnax\AirwallexLaravel\Tests\Support\TestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';
if (! isset($argv) || count($argv) !== 3 || getenv('AIRWALLEX_TEST_DATABASE') !== 'mysql') {
    throw new RuntimeException('Intent worker requires a disposable MySQL database, barrier and customer.');
}
[$script, $barrier, $customerId] = $argv;
$app = new Application(dirname(__DIR__, 2));
Application::setInstance($app);
$app->instance('config', new Repository(['database' => ['default' => 'race']]));
$capsule = new Capsule($app);
$capsule->addConnection(TestDatabase::connection(), 'race');
$capsule->getDatabaseManager()->setDefaultConnection('race');
$capsule->setAsGlobal();
$capsule->bootEloquent();
$app->instance('db', $capsule->getDatabaseManager());
Facade::setFacadeApplication($app);
Model::encryptUsing(new Encrypter(str_repeat('a', 32), 'AES-256-CBC'));

$customer = Customer::query()->findOrFail($customerId);
$app->instance(Context::class, new Context($customer->environment, $customer->account_id));
$factory = new HttpFactory;
$http = new FakeHttpClient([FakeHttpClient::login(), new RuntimeException('Synthetic lost create response.')]);
$app->instance(Client::class, new Client(new Sdk(Environment::Sandbox, new Credentials('synthetic-client', 'synthetic-key'), $http, $factory, $factory, loginAccountId: $customer->account_id)));

fwrite(STDOUT, "READY\n");
$deadline = microtime(true) + 10;
while (! file_exists($barrier)) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Intent barrier timeout.');
    }
    usleep(1000);
}

try {
    $app->make(Intents::class)->create($customer, 'race-'.$customerId, 'race-order', '1.00', 'USD');
    $outcome = 'unexpected_success';
} catch (ConflictException) {
    $outcome = 'conflict';
} catch (AmbiguousOperationException) {
    $outcome = 'ambiguous';
}
$writes = count(array_filter($http->requests, fn ($request) => $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/payment_intents/create')));
fwrite(STDOUT, json_encode(['outcome' => $outcome, 'writes' => $writes], JSON_THROW_ON_ERROR));
