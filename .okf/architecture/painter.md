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
* **Depth.** Every target has a depth buffer, since the stencil's renderbuffer is `GL_DEPTH24_STENCIL8`. When the application asks for depth (`config.painting.depth`), it is cleared to 1 wherever colour is cleared, with `glDepthMask` set first, as a clear obeys it. 1 is the clear depth a context starts with, and the context is the painter's own. The setting is read once, as the painter is made. Resolving, copying and showing move colour alone.
* **A target of a caller's shape** is an `OpenGLShapedTarget`. With one sample its framebuffer is around the textures a later draw reads: one for each colour, at `GL_COLOR_ATTACHMENT0` on, in `GL_RGBA8`, `GL_RGBA16F` or `GL_R8`, and `glDrawBuffers` names them all so a fragment output at location N goes to colour N. Depth and stencil are a `GL_DEPTH24_STENCIL8` texture when the depth is read, which a shader reads as its depth, and a renderbuffer when not. With four samples the one colour and the depth and stencil are renderbuffers, resolved into a texture at each pass's end. A framebuffer OpenGL calls incomplete is refused, logged: a format the context does not draw into. A target has depth of its own, whatever the frame has. The limits are OpenGL's: the smaller of `GL_MAX_TEXTURE_SIZE` and `GL_MAX_VIEWPORT_DIMS`, and the fewest of `GL_MAX_COLOR_ATTACHMENTS`, `GL_MAX_DRAW_BUFFERS` and the eight attachment points ext-opengl names. Making one while a pass is open binds that pass's framebuffer again.
* `clipSpaceYDown()` is true, so the base draws every frame turned over and a texture's first row is the frame's top: a read needs no turning, a rectangle's `y` is OpenGL's own, and `rendersBottomUp()` is false. `show()` alone turns the rows back, blitting into framebuffer 0 with its y ends swapped.
* `beginPass` clears each rectangle with a scissored `glClear`. `endPass` resolves with `glBlitFramebuffer`. `copyTarget` resolves the source's samples into the copy's texture, since a copy is only read.
* `readInto` reads the resolved texture as BGRA with `GL_PACK_ROW_LENGTH` the memory's pitch in pixels. `makeMemory` is a pixel-pack buffer mapped once for reading and writing, unbound, and kept mapped until `freeMemory`.

# Draws
* State is set for each draw: program, scissor, `glBlendFuncSeparate`, `glColorMask`, stencil, depth, facing, values, textures, vertices, then `glDrawArraysInstanced` or `glDrawElementsInstanced`.
* **A draw's state.** `takesDrawState()` is true. A draw that compares nothing and writes nothing turns `GL_DEPTH_TEST` off; one that only writes tests with `GL_ALWAYS`, since OpenGL writes depth only where it tests. Frames are drawn turned over, so a front that runs counter-clockwise in the picture is `GL_CW`. A draw that culls nothing sets `GL_CCW`, the default the stencil's two faces go by.
* **Clip space.** `clipSpaceDepthFromZero()` is false: OpenGL clips from -1. A portable shader writes 0 to 1, and its compiler maps that as it writes the GLSL: `topside-spirv-cross` from 0.12.1, and this suite's own fixture, set SPIRV-Cross's depth fix-up.
* **Buffers.** A mesh or index set is one buffer object, from a string or from a `MemorySpan`'s address, filled through `GL_ARRAY_BUFFER` so the vertex array's index binding is left alone. `update()` is `glBufferSubData`, which OpenGL keeps in order with the draws around it. An index buffer is bound after the vertex array, at each indexed draw.
* Values go in one uniform buffer at binding point 0. A texture at binding `b` is on unit `b` with a cached sampler object. Vertices are a mesh's buffer or one stream buffer, on the painter's one vertex array; `UINT` goes through `glVertexAttribIPointer`. A mesh that steps by instance starts at `$first` through the attributes' offset.

# Threads
* `leavesMainThread()` is false on macOS and true on Linux; `leavesProcess()` is false.[^bridge] A package's drawer, named in `config.painting.drawers`, is handed the painter on either side; nothing here is written for it.

[^painter]: OpenGLPainter
[^context]: OpenGLContext
[^bridge]: OpenGLPaintingBridge
[^provider]: OpenGLServiceProvider
[^config]: config/opengl.php
