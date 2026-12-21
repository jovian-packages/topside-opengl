---
type: Module
title: Painter
description: OpenGLPainter, Painting's opengl library painter, its context, bridge, API and provider.
resource: src/Painting/OpenGLPainter.php
tags: [opengl, opengl-es, painting, shaders, glsl]
status: draft
generated: { by: claude-fable/5.2, at: 2026-12-17T18:00:00-05:00 }
sources:
  - id: painter
    resource: src/Painting/OpenGLPainter.php
    title: OpenGLPainter
  - id: context
    resource: src/Painting/OpenGLContext.php
    title: OpenGLContext
  - id: bridge
    resource: src/Painting/OpenGLPaintingBridge.php
    title: OpenGLPaintingBridge
  - id: provider
    resource: src/Providers/OpenGLServiceProvider.php
    title: OpenGLServiceProvider
  - id: config
    resource: config/opengl.php
    title: config/opengl.php
---
# Role
* Topside's `ShaderPainter` turns the fifteen drawing commands, and a caller's meshes, into passes and draws. `OpenGLPainter` fills its hooks with the calls OpenGL 4.1 core and OpenGL ES 3.0 share; it holds no shader.[^painter]
* The provider merges `config/opengl.php` under `painting.libraries.opengl` and adds `opengl` to Painting's libraries. The painter reads shaders in the language `language` names: `glsl-410` on macOS, `glsl-es-300` on Linux.[^provider][^config]

# Contexts
* A painter makes one `OpenGLContext` with its first target and releases it in `release()`. Its `place` is `offscreen`, `window` on macOS, or the handle's kind and display on Linux; a target for another place is refused and logged, since EGL contexts of two displays share nothing.[^context]
* Offscreen: `CGLChoosePixelFormat` for 4.1 core and `CGLCreateContext`; or `eglGetPlatformDisplay(EGL_PLATFORM_SURFACELESS_MESA)` and an ES 3.0 context current with no surface.
* On a handle: `COCOA_WINDOW` (its `contentView()`) or `COCOA_VIEW` through `NSOpenGLContext::setView`, on a view set to `wantsBestResolutionOpenGLSurface` so its surface is the backing's pixels as the surface's geometry is, with `update()` at each new target; `X11_WINDOW` through `eglCreateWindowSurface` with the window's id; `WAYLAND_SURFACE` through `wl_egl_window_create` and `eglCreateWindowSurface`, resized with `wl_egl_window_resize`. `COCOA_LAYER` is refused.
* `current()` makes the context current when it is not; every hook calls it. On Linux a context is refused when it lacks `GL_EXT_texture_format_BGRA8888` or `GL_EXT_read_format_bgra`.

# Programs
* `compileShader` compiles and links, logging the driver's info log on a refusal. Then, for each binding the two stages' `bindings` name: `glUniformBlockBinding` when the name is a block, `glUniform1i` when it is a sampler. A name the program lacks is skipped.[^painter]

# Targets
* Two 4-sample renderbuffers, `GL_RGBA8` and `GL_DEPTH24_STENCIL8`, on one framebuffer; a `GL_RGBA8` texture on another. ES 3.0 has no multisampled texture. A new target is cleared.
* `clipSpaceYDown()` is true, so the base draws every frame turned over and a texture's first row is the frame's top: a read needs no turning, a rectangle's `y` is OpenGL's own, and `rendersBottomUp()` is false. `show()` alone turns the rows back, blitting into framebuffer 0 with its y ends swapped.
* `beginPass` clears each rectangle with a scissored `glClear`. `endPass` resolves with `glBlitFramebuffer`. `copyTarget` resolves the source's samples into the copy's texture, since a copy is only read.
* `readInto` reads the resolved texture as BGRA with `GL_PACK_ROW_LENGTH` the memory's pitch in pixels. `makeMemory` is a pixel-pack buffer mapped once for reading and writing, unbound, and kept mapped until `freeMemory`.

# Draws
* State is set for each draw: program, scissor, `glBlendFuncSeparate`, `glColorMask`, stencil, values, textures, vertices, then `glDrawArraysInstanced`.
* Values go in one uniform buffer at binding point 0. A texture at binding `b` is on unit `b` with a cached sampler object. Vertices are a mesh's buffer or one stream buffer, on the painter's one vertex array; `UINT` goes through `glVertexAttribIPointer`. A mesh that steps by instance starts at `$first` through the attributes' offset.

# Threads
* `leavesMainThread()` is false on macOS and true on Linux; `leavesProcess()` is false.[^bridge]

[^painter]: OpenGLPainter
[^context]: OpenGLContext
[^bridge]: OpenGLPaintingBridge
[^provider]: OpenGLServiceProvider
[^config]: config/opengl.php
