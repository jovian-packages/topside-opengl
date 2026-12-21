# Log

## 2026-12-21

* **Independent fixtures** use native shader translation, Blend2D and GLFW. Three Ubuntu jobs verify all five offscreen extensions. The fnk Pi passed three tests on each NTS line and four on PHP 8.6 ZTS. macOS PHP 8.4 passed three offscreen tests and the separate window test. See [testing](runbooks/testing.md).

* **0.12.0**: promoted to topside's 0.12 line: every requirement and the branch alias at 0.12, Pest 5, CI on the 0.12.x branches. The suite had no performance tests to remove.

## 2026-12-17

* **Text**: the suite draws a line Blend2D set and compares it with Blend2D's own frame, within 1 in 255. Passes on the Mac, and on `fnk` (V3D, PHP 8.4 ZTS) inline and on a painting thread. V3D first gave 19 pixels off by 2 in 255, which topside's nearest sampling of glyph masks ended. [testing](runbooks/testing.md)
* **0.11.6**: the `opengl` painting library for topside's Painting, on ext-opengl. `OpenGLPainter` extends topside's `ShaderPainter` and fills its hooks for OpenGL 4.1 core and OpenGL ES 3.0 alike. A context of the painter's own, offscreen or on a handle. Bindings told by the names a source carries. [painter](architecture/painter.md)
* Every shared painting scene passes offscreen, and a caller's own shader draws three instanced squares with a `UINT` attribute, three textures and a capture: 2 passed and the thread test skipped on the Mac, Homebrew PHP 8.4 ZTS, `4.1 Metal - 89.4`, GLSL 4.10; 3 passed, the thread route among them, on the `fnk` Pi, PHP 8.4 ZTS, OpenGL ES 3.1 Mesa 26.2.6 on V3D 7.1.7.0, GLSL ES 3.00. [testing](runbooks/testing.md)
* The same two tests pass on two NVIDIA drivers, where the thread test is skipped for want of ext-parallel: `gamingpc`, Ubuntu 24.04, PHP 8.4 NTS, OpenGL ES 3.2 NVIDIA 595.99.02 on an RTX 5070 Ti; `jetson-zts`, Ubuntu 24.04 aarch64, PHP 8.4 ZTS, OpenGL ES 3.2 NVIDIA 595.78 on a Tegra Orin. Both list the two BGRA extensions. [testing](runbooks/testing.md)
* **On a panel**: the gauge application of Metal's smoke run with `painting.default` `opengl`, on the Mac, PHP 8.4 ZTS, inline: a face replayed with `drawBuffer()`, a 60 Hz timer, one frame in flight, each frame naming what changed, presented on a 240×240 GC9A01 over an FT232H at 30 MHz through `pixman,lvgl`. 20 s: 1174 of 1174 ticks painted and presented, 58.7 frames a second. Submit to painted: avg 5.22, p50 5.11, p95 5.82 ms. Mux and send: avg 5.05, p50 4.42, p95 10.68 ms. The frames are read into the buffer the painter keeps mapped, since the application prepares with no memory. [testing](runbooks/testing.md)
* **On a window**: `tests/Feature/OpenGLOnWindowTest.php` passed on the Mac, Homebrew PHP 8.4 ZTS: one GLFW window staged with a `ShaderSurface` naming no API, an `NSOpenGLContext` of the painter's own set on its content view, three frames blitted and swapped, the painter prepared on the surface a second time on the same context, and nothing logged, OpenGL errors included. The test asserts what the painter and OpenGL report, not the pixels on the glass. [testing](runbooks/testing.md)
* Found on the way: SPIRV-Cross's GLSL 4.10 wrote `layout(binding = …)` for the 420pack extension, which macOS's 4.1 refuses; `topside-spirv-cross`'s `glsl-410` target now turns it off. ext-opengl gained `glVertexAttribIPointer`.
* Created the bundle. README, SECURITY.md and AGENTS.md in the house style; `.github/workflows/tests.yml`.
