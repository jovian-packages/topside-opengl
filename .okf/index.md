---
okf_version: "0.2"
---

# jovian/topside-opengl

* [Painter](architecture/painter.md) - OpenGLPainter fills topside's shader painter hooks with the calls OpenGL 4.1 core and ES 3.0 share: a context of its own per painter, bindings told by name, 4-sample renderbuffers resolved into a texture, frames drawn turned over, read as BGRA or blitted to a window.

# Runbooks

* [Testing](runbooks/testing.md) - Run the shared scenes, text comparison, custom shader and Linux thread route with native fixtures. Includes the separate GLFW window test and CI setup.
