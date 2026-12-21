<?php

namespace Jovian\Graphics\OpenGL\Providers;

use ReflectionException;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Graphics\OpenGL\Painting\OpenGLPaintingBridge;

class OpenGLServiceProvider extends ServiceProvider
{
    /**
     * @throws ReflectionException
     */
    public function register(): void
    {
        $this->mergeConfigs();

        $this->app->registerSingleton(
            'painting-bridge:opengl',
            fn(FrameworkCore $app) => new OpenGLPaintingBridge($app),
        );
    }

    public function boot(): void
    {
        $this->publishConfigs();
    }

    protected function configs(): array
    {
        $dir = dirname(__DIR__, 2).'/config';

        return ['painting.libraries.opengl' => "{$dir}/opengl.php"];
    }

    protected function mergeConfigs(): void
    {
        foreach ($this->configs() as $key => $path) {
            $this->mergeConfigFrom($path, $key);
        }
    }

    protected function publishConfigs(): void
    {
        $published = [];
        foreach ($this->configs() as $key => $path) {
            $published[$path] = $this->app->configPath("{$key}.php");
        }

        $this->publishes($published, 'surface-config');
    }
}
