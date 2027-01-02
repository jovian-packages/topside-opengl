# jovian/topside-opengl

Render [Venusian Topside](https://github.com/VenusianPHP/topside) command buffers and custom meshes into memory or onto a window. The `opengl` painter uses OpenGL ES 3.0 on Linux and OpenGL 4.1 core on macOS.

## Requirements

- PHP `~8.4.27 || ^8.5.12`, including PHP 8.6, with [ext-opengl](https://github.com/php-io-extensions/opengl) `^0.12.0`.
- On Linux, EGL and a GLES context supporting `GL_EXT_texture_format_BGRA8888` and `GL_EXT_read_format_bgra`. Offscreen painting works with surfaceless Mesa.
- On macOS, [ext-appkit](https://github.com/php-io-extensions/appkit) 0.12 for window targets. Offscreen painting uses CGL.
- Application shader sets in the target dialect, or registered compilers that can translate them. The test shaders are for verification only.

## Install

Choose the extension that matches your PHP series and thread mode. These examples use PHP 8.4 NTS.

| Platform | Command |
|---|---|
| Debian or Ubuntu with the [APT repository](https://github.com/php-io-extensions/apt) configured | `sudo apt install php8.4-opengl` |
| macOS with [Homebrew](https://github.com/php-io-extensions/homebrew-tap) | `brew install php-io-extensions/tap/php8.4-opengl` |

Check the CLI module and install the package in your Topside application when the Composer release is available.

```bash
php --ri opengl
composer require jovian/topside-opengl:^0.12.0
```

Venusian discovers [OpenGLServiceProvider](src/Providers/OpenGLServiceProvider.php) through Composer. Set `DEFAULT_PAINTING_ENGINE=opengl` and register your shader sets in `painting.shaders`. Select `whole` or `lazily` for each set. Configure `painting.compilers` for source translation and `painting.text` for text if needed. The application chooses those drivers independently.

## Usage

Once Topside's painting service is running, prepare a painter on an attached shader surface and submit a frame through the application event loop.

```php
use Surface\Drawing\CommandBuffer;
use Surface\Painting\Painting;

$painter = Painting::painter('main');
if (!$painter?->prepareOn($surface)) {
    throw new RuntimeException('Could not prepare the OpenGL surface.');
}

$frame = new CommandBuffer();
$frame->paint(0xFF112233);
$frame->fillRect(40.0, 40.0, 120.0, 80.0, 0xFFFFCC00);
$frame->finish();
$result = $loop->await($painter->submit($frame));
```

For offscreen output, prepare a separate painter with `prepare($geometry, $format)`. Read `memory()` after a successful frame. A window painter presents directly and returns no pixel memory.

A painter also draws with a shader of the caller's own, through `DrawsMeshes`: `mesh()`, `data()`, `draw()`, `capture()`, `offscreen()`, `target()` and `into()`. A target is of the caller's own shape: its size, up to eight colours in `BGRA_8`, `RGBA_16_FLOAT` or `R_8`, depth of its own that a later draw may read, and 1 or 4 samples.

## Config

`config/opengl.php`, merged under `painting.libraries.opengl`:

| Key | Default | Meaning |
|---|---|---|
| `language` | `glsl-410` on macOS, `glsl-es-300` on Linux (`OPENGL_SHADING_LANGUAGE`) | the name the application's shaders and compilers give the context's shading language |

## Behaviour

- **Names for bindings.** GLSL 4.10 and GLSL ES 3.00 have no binding qualifier. A source carries the name of the block or sampler at each binding in `ShaderSource::$bindings`. Provide these names in hand-written sources and preserve them during translation. The painter tells a linked program its bindings by those names.
- **Contexts.** A painter makes one context with its first target and keeps it until it is released: CGL or surfaceless EGL offscreen; an `NSOpenGLContext` on a view, or an EGL window surface on an X11 window or a Wayland surface. A painter is prepared offscreen or on windows of one display for its whole life; another place is refused and logged.
- **Targets.** A frame is drawn four samples to a pixel into `GL_RGBA8` and `GL_DEPTH24_STENCIL8` renderbuffers and resolved into a texture. Offscreen, the resolved frame is read as BGRA into the memory the painter was prepared into, as ARGB8888 or XRGB8888 with no conversion.
- **Custom meshes.** A draw may test and write depth, cull by facing and draw through indices, and mesh data may come from memory by address. Depth needs `PAINTING_DEPTH=true`. A portable shader writes depth from 0 to 1; [Topside SPIRV-Cross](https://github.com/jovian-packages/topside-spirv-cross) 0.12.1 or later maps it onto OpenGL's clip space. Inside a recording, or on a painting thread, these calls are made by a drawer the application names in `config.painting.drawers`.
- **Memory.** Prepared with none, the painter lends a buffer it keeps mapped.
- **On a window.** A surface whose API name is null or `opengl`, with a `COCOA_WINDOW`, `COCOA_VIEW`, `X11_WINDOW` or `WAYLAND_SURFACE` handle. A frame is shown by a blit into the window's framebuffer and a swap; nothing is paced. A `COCOA_LAYER` is refused: a plain layer takes no OpenGL context.
- **Text.** The painter makes each glyph's pixels on the graphics card. The library `config.painting.text` names sets the text and hands over the shapes of its glyphs, which are uploaded once, and its font shader; [jovian/topside-harfbuzz](https://github.com/jovian-packages/topside-harfbuzz) is one. A line that moves, turns or grows is drawn from what is there already. A library that supplies no shapes, such as `blend2d`, draws no text here, and the reason is logged.
- **Threads.** On Linux painters may run on a painting thread. On macOS they stay on the main thread. They never run in a worker process.
- **Blend modes.** NORMAL, SCREEN and ADD; every other mode draws as NORMAL and is logged once, as topside's shader painter rules.
- **Refusals.** A draw whose role has no shader draws nothing and is logged once. A shader the driver cannot compile or link is logged with its info log.

## Testing

The offscreen suite needs the 0.12 releases of `ext-opengl`, `ext-glslang`, `ext-spirv_cross` and `ext-posi`. In a disposable checkout run

```bash
composer install
php -d memory_limit=128M vendor/bin/pest --ci
```

The [testing runbook](.okf/runbooks/testing.md) covers Linux painting threads and the separate GLFW window test. See [SECURITY.md](SECURITY.md) for private reporting and [LICENSE](LICENSE) for the MIT license.
