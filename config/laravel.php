<?php

use Xincheng\Health\checks\KafkaCheck;
use Xincheng\Health\checks\TdengineCheck;
use Xincheng\Health\Laravel\Checks\DbCheck;
use Xincheng\Health\Laravel\Checks\ElasticsearchCheck;
use Xincheng\Health\Laravel\Checks\QueueCheck;
use Xincheng\Health\Laravel\Checks\RabbitMqCheck;
use Xincheng\Health\Laravel\Checks\RedisCheck;

return [
    'autoRegisterRoutes' => true,
    'prefix' => '',
    'middleware' => [],

    // Laravel ships example database connections. Opt in with a list of
    // additional connection names, or true for all configured connections.
    'autoDiscover' => false,
    'checks' => [
        'db' => [
            'class' => DbCheck::class,
            'name' => 'Primary DB',
            'connection' => null,
        ],
        'redis' => [
            'class' => RedisCheck::class,
            'name' => 'Redis',
            'connection' => null,
        ],
        'queue' => [
            'class' => QueueCheck::class,
            'name' => 'Queue',
            'connection' => null,
        ],
        'mongodb' => [
            'class' => DbCheck::class,
            'name' => 'MongoDB',
            'componentId' => 'db',
            'connection' => 'mongodb',
        ],
        'elasticsearch' => [
            'class' => ElasticsearchCheck::class,
            'name' => 'Elasticsearch',
        ],
        'rabbitmq' => [
            'class' => RabbitMqCheck::class,
            'name' => 'RabbitMQ',
        ],
        'tdengine' => [
            'class' => TdengineCheck::class,
            'name' => 'TDengine',
        ],
        'kafka' => [
            'class' => KafkaCheck::class,
            'name' => 'Kafka',
        ],
    ],
];
