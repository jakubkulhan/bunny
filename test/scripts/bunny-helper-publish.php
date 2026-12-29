<?php

declare(strict_types=1);

use Bunny\Configuration;
use Bunny\Helper;
use Bunny\Test\Library\Environment;

require __DIR__ . '/../../vendor/autoload.php';

Helper::sync(Configuration::fromDSN(Environment::getTestRabbitMqConnectionUri()))->publish('hi', routingKey: 'helper_publish_test', timeout: 10);
