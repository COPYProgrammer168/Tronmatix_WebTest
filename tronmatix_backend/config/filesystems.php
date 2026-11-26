<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // Private bucket for database dumps. Never point DB_BACKUP_DISK at
        // the public 's3' disk above: its r2.dev URL exposes every object.
        's3_backup' => [
            'driver' => 's3',
            'key' => env('DB_BACKUP_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('DB_BACKUP_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('DB_BACKUP_REGION', env('AWS_DEFAULT_REGION')),
            'bucket' => env('DB_BACKUP_BUCKET', 'tronmatix-backups'),
            'endpoint' => env('DB_BACKUP_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('DB_BACKUP_USE_PATH_STYLE_ENDPOINT', true),
            'throw' => true,
            'report' => false,
        ],

        // S3-compatible bucket (Cloudflare R2, AWS S3, MinIO, ...) that the
        // db:backup command uploads gzipped SQL dumps to.
        'backups' => [
            'driver' => 's3',
            'key' => env('DB_BACKUP_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('DB_BACKUP_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('DB_BACKUP_REGION', env('AWS_DEFAULT_REGION')),
            'bucket' => env('DB_BACKUP_BUCKET'),
            'endpoint' => env('DB_BACKUP_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('DB_BACKUP_USE_PATH_STYLE_ENDPOINT', true),
            'throw' => true,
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
