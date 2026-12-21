# Agent guidance — jovian/topside-opengl

1. **Read [`.okf/index.md`](.okf/index.md) first.** Open only the concepts the change touches.
2. **The contract is Topside's** (`Surface\Painting\Shading\ShaderPainter` and its hooks, `Surface\Contracts\Painting\Shading\*`). Ask before assuming a change to it. The design is topside's `designs/painting-opengl.md`.
3. **This package ships no shaders.** A painter draws with the shaders of the sets it is handed, in the language config names: `glsl-410` on macOS, `glsl-es-300` on Linux. It compiles nothing but that GLSL, through the driver's own compiler.
4. **One painter for two dialects.** Only calls OpenGL 4.1 core and OpenGL ES 3.0 share are used. What differs is the context (CGL or `NSOpenGLContext`; EGL) and the name of BGRA (`GL_BGRA`; `GL_BGRA_EXT` with its two extensions). No pixel is ever converted in PHP.
5. **Bindings are told by name.** Neither dialect has a binding qualifier, so a program's blocks and samplers are told their bindings from `ShaderSource::$bindings` after it links.
6. **A painter owns one context**, made with its first target and kept until release. Every hook makes it current first. A host's own context is never used. Frames are drawn turned over (`clipSpaceYDown()` true), so rows are where memory has them.
7. **Threads.** `leavesMainThread()` is false on macOS, where AppKit rules a context's view is set on the main thread, and true on Linux. `leavesProcess()` is false.
8. **Keep the package independent.** Use Surface and Voyager contracts and ext-opengl. Only macOS windows need ext-appkit. Keep other Jovian packages out of runtime, development and CI. Use native calls in test fixtures. Ask Angel before changing extension bindings.
9. **Test in a disposable copy.** Follow [the runbook](.okf/runbooks/testing.md). Exercise shared scenes, glyph masks and custom shaders offscreen on macOS and Linux. Keep the Linux thread route. Avoid machine-specific expectations, performance thresholds and artificial cases. Run the separate one-window test alone with Angel's approval.
10. **Keep CI to three Ubuntu jobs.** Verify all five modules for PHP 8.4, 8.5 and 8.6. Preserve exact-commit reuse on main, cancellation of superseded runs and branch-only pushes. Leave publishing separate.
11. **Keep the checkout clean.** Leave no vendor directory, lock file or scratch files. Maintain the README, security model, relevant knowledge notes with updated timestamps and the log.
12. **Version** 0.12.0, Topside's line.
