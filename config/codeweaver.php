<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Production Guard
    |--------------------------------------------------------------------------
    | CodeWeaver must never run in production. This is enforced at the
    | ServiceProvider level. Do not set allow_production to true.
    */
    'guard' => [
        'allow_production' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Schema Storage
    |--------------------------------------------------------------------------
    */
    'storage' => [
        'schemas_path'  => storage_path('codeweaver/schemas'),
        'versions_path' => storage_path('codeweaver/schemas/versions'),
        'max_versions'  => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Code Generation Targets
    |--------------------------------------------------------------------------
    | All generated code lives under app/BuilderGenerated/ to prevent
    | any collision with hand-written application code.
    */
    'generation' => [
        'namespace'      => 'App\\BuilderGenerated',
        'base_path'      => app_path('BuilderGenerated'),
        'views_path'     => resource_path('views/builder-generated'),
        'routes_file'    => base_path('routes/codeweaver.php'),
    ],

];