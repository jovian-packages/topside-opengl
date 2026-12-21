<?php

use Surface\Drawing\CommandBuffer;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Painting\Routing\RoutedSurfaceHost;
use Surface\Painting\Testing\SceneLog;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\Shading\ShaderCompiling;
require_once dirname(__DIR__).'/Fixtures/scene-check.php';

/*
 * One real window in the whole file, and the file's one test stages it. It is not in the default
 * suite: run it by its path, alone.
 */

it('prepares on a staged window that has no context of its own, and shows frames through a context the painter makes', function () {
    $log = new SceneLog();
    $app = makeOpenGLApp($log);
    $painting = $app['painting-bridge:opengl'];
    expect($painting->bringOnline())->toBeTrue();
    $host = new RoutedSurfaceHost($painting);
    $surface = $host->drawingSurface();
    $painter = $painting->painter('main');
    $window = null;

    try {
        expect((bool) glfwInit())->toBeTrue();
        glfwWindowHint(GLFW_CLIENT_API, GLFW_NO_API);
        $window = glfwCreateWindow(320, 240, 'Topside OpenGL');
        expect($window)->not->toBeNull();
        glfwPollEvents();
        glfwGetFramebufferSize($window, $width, $height);
        glfwGetWindowContentScale($window, $scale, $vertical);
        $geometry = new SurfaceGeometry($width, $height, $scale);
        $handle = match (glfwGetPlatform()) {
            GLFW_PLATFORM_COCOA => new NativeHandle(NativeHandleKind::COCOA_WINDOW, glfwGetCocoaWindow($window)),
            GLFW_PLATFORM_X11 => new NativeHandle(NativeHandleKind::X11_WINDOW, glfwGetX11Window($window), glfwGetX11Display()),
            GLFW_PLATFORM_WAYLAND => new NativeHandle(NativeHandleKind::WAYLAND_SURFACE, glfwGetWaylandWindow($window), glfwGetWaylandDisplay()),
        };

        expect($host->place($geometry, $handle))->toBeTrue()
            ->and($painter->load(RoleShaders::set('glsl')))->toBeTrue()
            ->and($painter->prepareOn($surface))->toBeTrue();

        $frame = new CommandBuffer();
        $frame->paint(0xFF112233);
        $frame->fillRect(40.0, 40.0, $geometry->width / 2.0, $geometry->height / 3.0, 0xFFFFCC00);
        $frame->finish();

        expect($painter->render($frame))->toBeTrue()
            ->and($painter->render($frame))->toBeTrue()
            ->and($painter->memory())->toBeNull();

        // The same surface again keeps the painter's context; a new target is made on it.
        expect($painter->prepareOn($surface))->toBeTrue()
            ->and($painter->render($frame))->toBeTrue()
            ->and($log->warnings())->toBe([]);
    } finally {
        $painter->release();
        $surface->detach($host);
        $surface->release($host);
        if ($window !== null) {
            glfwDestroyWindow($window);
        }
        glfwTerminate();
        $painting->takeOffline();
        ShaderCompiling::close();
    }
});
