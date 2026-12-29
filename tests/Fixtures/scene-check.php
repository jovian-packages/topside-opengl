<?php

/*
 * The app and the scene check this package's tests share, the routed-scenes child included. The
 * app is one that paints with OpenGL and compiles topside's reference role shaders from GLSL 450:
 * glslang makes SPIR-V, and SPIRV-Cross writes it as desktop or ES GLSL.
 */

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Painting\Testing\SceneCheck;
use Surface\Painting\Testing\SamplePoint;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\PaintingServiceProvider;
use Jovian\Graphics\OpenGL\Providers\OpenGLServiceProvider;
use Jovian\Graphics\OpenGL\Tests\Fixtures\SceneProvider;
use Jovian\Graphics\OpenGL\Tests\Fixtures\TextLine;
use Surface\Contracts\Drawing\Commands\FontSource;

/**
 * @param array<string, string> $drawers config.painting.drawers, there before any provider reads it
 */
function makeOpenGLApp(?object $log = null, array $drawers = []): RenderedInstance
{
    $root = dirname(__DIR__, 2);
    $app = new RenderedInstance($root);
    $app->registerInstance('config', new Repository([
        'painting' => require "{$root}/vendor/venusian/topside/config/painting.php",
    ]));
    $app['config']['painting.compilers'] = ['reference'];
    $app['config']['painting.shader-compilers.reference.provider'] = SceneProvider::class;
    $app['config']['painting.shader-cache'] = null;
    $app['config']['painting.drawers'] = $drawers;

    if (!is_null($log)) {
        $app->registerInstance('log', $log);
    }

    foreach ([PaintingServiceProvider::class, SceneProvider::class, OpenGLServiceProvider::class] as $provider) {
        $app->register($provider);
    }

    return $app;
}

function makeOpenGLTextApp(?object $log = null): RenderedInstance
{
    $app = makeOpenGLApp($log);
    $app['config']['painting.default'] = 'opengl';
    $app['config']['painting.text'] = 'blend2d';

    return $app;
}

function bodyLine(): TextLine
{
    $font = PHP_OS_FAMILY === 'Darwin'
        ? '/System/Library/Fonts/Helvetica.ttc'
        : '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

    return new TextLine(new FontSource($font), 32.0, 'Hamburgefonstiv 0123');
}

/**
 * Every shared scene, drawn with the reference role shaders.
 */
function openGLSceneCheck(): SceneCheck
{
    return (new SceneCheck(
        fn(int $bytes) => posi_mem_alloc($bytes),
        fn(int $address, string $bytes) => posi_mem_write($address, $bytes),
        fn(int $address, int $bytes, int $offset) => posi_mem_read($address, $bytes, $offset),
        fn(int $address) => posi_mem_free($address),
    ))
        ->shaders(RoleShaders::set('glsl'))
        // A shader painter blends with factors: NORMAL, SCREEN and ADD; every other mode draws as NORMAL.
        ->fallback('blend_modes', 'does not support blend mode', fn(SamplePoint $point) => !in_array(
            $point->blend_mode,
            [BlendMode::NORMAL, BlendMode::SCREEN, BlendMode::ADD],
            true,
        ))
        ->fallback('blend_inside_clip', 'does not support blend mode [MULTIPLY]');
}
