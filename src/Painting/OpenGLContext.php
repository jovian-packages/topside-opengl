<?php

namespace Jovian\Graphics\OpenGL\Painting;

use NSView;
use NSWindow;
use Throwable;
use EGLConfig;
use EGLContext;
use EGLDisplay;
use EGLSurface;
use CGLContextObj;
use NSOpenGLContext;
use NSOpenGLPixelFormat;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;

/**
 * One painter's OpenGL context, made for where its first target is: offscreen, or a window of one
 * display. macOS gives OpenGL 4.1 core through CGL, or through an NSOpenGLContext on a view; Linux
 * gives OpenGL ES 3.0 or later through EGL, with no surface or with a window's.
 */
final class OpenGLContext
{
    /** A CGL context made for no window. */
    private ?CGLContextObj $cgl = null;

    /** The context a view is drawn through. */
    private ?NSOpenGLContext $cocoa = null;

    private ?EGLDisplay $display = null;
    private ?EGLContext $egl = null;
    private ?EGLSurface $surface = null;

    /** The wl_egl_window a Wayland surface is drawn through, 0 when there is none. */
    private int $wayland_window = 0;

    /**
     * @param string $place 'offscreen', or the handle's kind and display for a window
     */
    private function __construct(
        public readonly string $place,
    ) {}

    public static function placeOf(?NativeHandle $handle): string
    {
        return is_null($handle) ? 'offscreen' : (self::onDarwin() ? 'window' : "{$handle->kind->name}:{$handle->display}");
    }

    public static function onDarwin(): bool
    {
        return PHP_OS_FAMILY === 'Darwin';
    }

    /**
     * A context for no window; null, with $refusal saying why, when the platform makes none.
     */
    public static function offscreen(?string &$refusal): ?self
    {
        $made = new self('offscreen');
        $refusal = self::onDarwin() ? $made->openCGL() : $made->openEGL(EGL_PLATFORM_SURFACELESS_MESA, null, EGL_PBUFFER_BIT, 0, 0, 0);
        $refusal ??= $made->current() ? $made->lacking() : 'the context could not be made current';

        if (!is_null($refusal)) {
            $made->release();
        }

        return is_null($refusal) ? $made : null;
    }

    /**
     * A context that draws on the window, view or surface the handle is; null, with $refusal saying
     * why. $width and $height are the surface's pixels, which a Wayland window is made at.
     */
    public static function onHandle(NativeHandle $handle, int $width, int $height, ?string &$refusal): ?self
    {
        $made = new self(self::placeOf($handle));
        $refusal = match ($handle->kind) {
            NativeHandleKind::COCOA_WINDOW, NativeHandleKind::COCOA_VIEW => $made->openCocoa($handle),
            NativeHandleKind::COCOA_LAYER => 'a plain layer takes no OpenGL context',
            NativeHandleKind::X11_WINDOW => self::onDarwin()
                ? 'macOS draws on no X11 window'
                : $made->openEGL(EGL_PLATFORM_X11_KHR, $handle->display, EGL_WINDOW_BIT, $handle->address, 0, 0),
            NativeHandleKind::WAYLAND_SURFACE => self::onDarwin()
                ? 'macOS draws on no Wayland surface'
                : $made->openEGL(EGL_PLATFORM_WAYLAND_KHR, $handle->display, EGL_WINDOW_BIT, $handle->address, $width, $height),
        };
        $refusal ??= $made->current() ? $made->lacking() : 'the context could not be made current';

        if (!is_null($refusal)) {
            $made->release();
        }

        return is_null($refusal) ? $made : null;
    }

    public function drawsOnWindow(): bool
    {
        return $this->place !== 'offscreen';
    }

    /**
     * Makes this context the thread's current one when it is not.
     */
    public function current(): bool
    {
        if (self::onDarwin()) {
            $mine = $this->cocoa?->CGLContextObj() ?? $this->cgl?->pointer() ?? 0;

            if (($mine === 0) || (CGLGetCurrentContext()?->pointer() === $mine)) {
                return $mine !== 0;
            }

            if (!is_null($this->cocoa)) {
                $this->cocoa->makeCurrentContext();

                return true;
            }

            return CGLSetCurrentContext($this->cgl) === kCGLNoError;
        }

        if (is_null($this->egl) || is_null($this->display)) {
            return false;
        }

        return (eglGetCurrentContext()?->pointer() === $this->egl->pointer())
            || eglMakeCurrent($this->display, $this->surface, $this->surface, $this->egl);
    }

    /**
     * Follows the window to a new size: AppKit's context is told its view changed, and a Wayland
     * window is resized. An X11 window's surface follows by itself.
     */
    public function resized(int $width, int $height): void
    {
        $this->cocoa?->update();

        if ($this->wayland_window !== 0) {
            wl_egl_window_resize($this->wayland_window, $width, $height, 0, 0);
        }
    }

    /**
     * Shows the window's back buffer.
     */
    public function swap(): bool
    {
        if (!is_null($this->cocoa)) {
            $this->cocoa->flushBuffer();

            return true;
        }

        return !is_null($this->display) && !is_null($this->surface) && eglSwapBuffers($this->display, $this->surface);
    }

    public function release(): void
    {
        if (self::onDarwin()) {
            $mine = $this->cocoa?->CGLContextObj() ?? $this->cgl?->pointer() ?? 0;

            if (($mine !== 0) && (CGLGetCurrentContext()?->pointer() === $mine)) {
                CGLSetCurrentContext(null);
            }

            $this->cocoa?->setView(null);
            $this->cocoa = null;

            if (!is_null($this->cgl)) {
                CGLReleaseContext($this->cgl);
                $this->cgl = null;
            }

            return;
        }

        if (!is_null($this->display)) {
            if (!is_null($this->egl) && (eglGetCurrentContext()?->pointer() === $this->egl->pointer())) {
                eglMakeCurrent($this->display, null, null, null);
            }

            if (!is_null($this->surface)) {
                eglDestroySurface($this->display, $this->surface);
            }

            if (!is_null($this->egl)) {
                eglDestroyContext($this->display, $this->egl);
            }
        }

        if ($this->wayland_window !== 0) {
            wl_egl_window_destroy($this->wayland_window);
        }

        $this->surface = null;
        $this->egl = null;
        $this->display = null;
        $this->wayland_window = 0;
    }

    private function openCGL(): ?string
    {
        $error = CGLChoosePixelFormat([kCGLPFAOpenGLProfile, kCGLOGLPVersion_GL4_Core, kCGLPFAAccelerated, 0], $format, $count);

        if (($error !== kCGLNoError) || is_null($format)) {
            return 'CGL found no OpenGL 4.1 core pixel format: '.(CGLErrorString($error) ?? 'no reason given');
        }

        $error = CGLCreateContext($format, null, $context);
        CGLDestroyPixelFormat($format);

        if (($error !== kCGLNoError) || is_null($context)) {
            return 'CGL made no context: '.(CGLErrorString($error) ?? 'no reason given');
        }

        $this->cgl = $context;

        return null;
    }

    private function openCocoa(NativeHandle $handle): ?string
    {
        if (!self::onDarwin() || !extension_loaded('appkit')) {
            return 'a view is drawn through an NSOpenGLContext, which needs ext-appkit on macOS';
        }

        try {
            $view = ($handle->kind === NativeHandleKind::COCOA_WINDOW)
                ? NSWindow::fromPointer($handle->address)?->contentView()
                : NSView::fromPointer($handle->address);
        } catch (Throwable $refused) {
            return "its handle is no {$handle->kind->name}: {$refused->getMessage()}";
        }

        if (is_null($view)) {
            return 'its handle leads to no view';
        }

        $format = NSOpenGLPixelFormat::initWithAttributes([
            NSOpenGLPFAOpenGLProfile, NSOpenGLProfileVersion4_1Core,
            NSOpenGLPFAAccelerated,
            NSOpenGLPFADoubleBuffer,
            NSOpenGLPFAColorSize, 24,
            NSOpenGLPFAAlphaSize, 8,
        ]);
        $context = is_null($format) ? null : NSOpenGLContext::initWithFormatShareContext($format, null);

        if (is_null($context)) {
            return is_null($format) ? 'AppKit found no OpenGL 4.1 core pixel format' : 'AppKit made no OpenGL context';
        }

        // The surface's geometry is in pixels, so the view's OpenGL surface is made at the backing's size.
        $view->setWantsBestResolutionOpenGLSurface(true);
        $context->setView($view);
        $this->cocoa = $context;

        return null;
    }

    /**
     * An EGL display for the platform, an OpenGL ES 3.0 context on it, and a window surface when
     * $window is one: an X11 window's id, or a wl_surface a wl_egl_window is made over.
     */
    private function openEGL(int $platform, ?int $native_display, int $surface_type, int $window, int $width, int $height): ?string
    {
        $this->display = eglGetPlatformDisplay($platform, $native_display, null);

        if (is_null($this->display) || !eglInitialize($this->display, $major, $minor)) {
            return 'EGL opened no display: error 0x'.dechex(eglGetError());
        }

        eglBindAPI(EGL_OPENGL_ES_API);
        $config = $this->config($surface_type);

        if (is_null($config) && ($surface_type === EGL_WINDOW_BIT)) {
            return 'EGL has no OpenGL ES 3 config with 8 bits of red, green, blue and alpha for a window';
        }

        $this->egl = eglCreateContext($this->display, $config, null, [EGL_CONTEXT_MAJOR_VERSION, 3, EGL_CONTEXT_MINOR_VERSION, 0, EGL_NONE]);

        if (is_null($this->egl)) {
            return 'EGL made no OpenGL ES 3.0 context: error 0x'.dechex(eglGetError());
        }

        if ($surface_type !== EGL_WINDOW_BIT) {
            return null;
        }

        if ($platform === EGL_PLATFORM_WAYLAND_KHR) {
            $this->wayland_window = wl_egl_window_create($window, max(1, $width), max(1, $height));

            if ($this->wayland_window === 0) {
                return 'wayland-egl made no window over the surface';
            }
        }

        $this->surface = eglCreateWindowSurface($this->display, $config, ($this->wayland_window !== 0) ? $this->wayland_window : $window, null);

        return is_null($this->surface) ? 'EGL made no window surface: error 0x'.dechex(eglGetError()) : null;
    }

    private function config(int $surface_type): ?EGLConfig
    {
        $found = eglChooseConfig($this->display, [
            EGL_RENDERABLE_TYPE, EGL_OPENGL_ES3_BIT,
            EGL_SURFACE_TYPE, $surface_type,
            EGL_RED_SIZE, 8,
            EGL_GREEN_SIZE, 8,
            EGL_BLUE_SIZE, 8,
            EGL_ALPHA_SIZE, 8,
            EGL_NONE,
        ], $configs, 1, $count);

        return ($found && !empty($configs)) ? $configs[0] : null;
    }

    /**
     * What the current context lacks to hand BGRA bytes over with no conversion; null when nothing.
     * OpenGL 4.1 has BGRA in its core. OpenGL ES has it as two extensions.
     */
    private function lacking(): ?string
    {
        if (self::onDarwin()) {
            return null;
        }

        glGetIntegerv(GL_NUM_EXTENSIONS, $count);
        $listed = [];

        for ($i = 0; $i < ($count[0] ?? 0); $i++) {
            $listed[glGetStringi(GL_EXTENSIONS, $i)] = true;
        }

        $missing = array_values(array_filter(
            ['GL_EXT_texture_format_BGRA8888', 'GL_EXT_read_format_bgra'],
            fn (string $name) => !isset($listed[$name]),
        ));

        return empty($missing) ? null : 'its OpenGL ES lacks '.implode(' and ', $missing).', so BGRA bytes would need converting';
    }
}
