<?php

use App\Support\DeploymentProfile;

// Perfil de implantação (DOS-006 / DTC-003): com duas ou mais réplicas o
// armazenamento local deixa de ser compartilhado. O padrão passa a ser o disco
// S3; instalações sem o adaptador S3 devem apontar `FILESYSTEM_DRIVER=shared`
// para um NFS montado em `SHARED_STORAGE_PATH`.
$filesystemReplicas = (int) env('REPLICA_COUNT', 1);
$filesystemDriver = env('FILESYSTEM_DRIVER');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => DeploymentProfile::resolve(
        is_string($filesystemDriver) ? $filesystemDriver : null,
        DeploymentProfile::filesystemDriver($filesystemReplicas)
    ),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been setup for each driver as an example of the required options.
    |
    | Drivers suportados nesta instalação: "local".
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => env('APP_STORAGE', storage_path('app')),
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
        ],

        // NFS/volume compartilhado alternativo ao S3. Use
        // FILESYSTEM_DRIVER=shared quando não houver adaptador S3 disponível.
        'shared' => [
            'driver' => 'local',
            'root' => env('SHARED_STORAGE_PATH', storage_path('app')),
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => filter_var(env('AWS_USE_PATH_STYLE_ENDPOINT', false), FILTER_VALIDATE_BOOLEAN),
            'throw' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
