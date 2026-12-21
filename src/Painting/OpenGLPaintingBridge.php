<?php

namespace Jovian\Graphics\OpenGL\Painting;

use Surface\Painting\PaintingLibraryConnectionBridge;
use Surface\Contracts\Painting\Painter as PainterContract;
use Jovian\Graphics\OpenGL\Providers\OpenGLServiceProvider;

class OpenGLPaintingBridge extends PaintingLibraryConnectionBridge
{
    public function bringOnline(): bool
    {
        /** @var OpenGLPaintingAPI $api */
        $api = $this->api;

        if (!$api->available()) {
            $this->logFailure('OpenGL painting library is not available: ext-opengl must be loaded.');

            return false;
        }

        return $this->occupied() || $this->occupy(true);
    }

    public function takeOffline(): bool
    {
        if (!$this->occupied()) {
            return true;
        }

        if ($this->paintersPrepared()) {
            $this->logFailure('OpenGL painting library refused to go offline: a painter still holds a target.');

            return false;
        }

        $this->occupy(false);

        return true;
    }

    /**
     * An EGL context is used on whichever thread makes it current, so on Linux a painter may run on a
     * thread of its own. On macOS a context is given its view, and told the view changed, on the main
     * thread alone, and this answer is for every painter the bridge makes.
     */
    public function leavesMainThread(): bool
    {
        return !OpenGLContext::onDarwin();
    }

    /**
     * A window's address means nothing in another process.
     */
    public function leavesProcess(): bool
    {
        return false;
    }

    public static function paintingSideProviders(): array
    {
        return [OpenGLServiceProvider::class];
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new OpenGLPaintingAPI();
    }

    protected function factoryPainter(string $name): ?PainterContract
    {
        $default = OpenGLContext::onDarwin() ? 'glsl-410' : 'glsl-es-300';
        $language = (string) ($this->app['config']['painting.libraries.opengl.language'] ?? $default);

        return new OpenGLPainter($name, $this, $language);
    }
}
