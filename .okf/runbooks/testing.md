---
type: Runbook
title: Testing
description: Verify native GLSL translation, offscreen rendering and a separate GLFW window on Topside 0.12.
resource: tests/
tags: [opengl, pest]
status: draft
generated: { by: codex, at: 2026-12-21T19:26:45+00:00 }
sources:
  - id: test
    resource: tests/Unit/OpenGLPainterTest.php
    title: OpenGLPainterTest
  - id: fixtures
    resource: tests/Fixtures/
    title: scene-check.php, routed-scenes.php, shaders/
  - id: ci
    resource: .github/workflows/tests.yml
    title: tests.yml
---
# Offscreen suite

Load opengl, glslang, spirv_cross, blend2d and posi from the 0.12 line. Use the same PHP configuration for child processes. Install DejaVu Sans on Linux. The macOS fixture uses the system Helvetica collection. From the checkout root, run the following in a fresh workbench for each PHP build.

```bash
workbench="$(mktemp -d)"
cp -R composer.json phpunit.xml src config tests "$workbench/"
cd "$workbench"
composer update --prefer-stable --no-interaction --no-progress
php -d memory_limit=128M vendor/bin/pest --ci
```

The reference compiler translates the GLSL 450 stages through SPIR-V into GLSL 4.10 or ES 3.00. Disable the 420pack extension, set the depth fix-up and reflect binding names for the linked program. The suite draws the shared scenes and a custom instanced shader with three textures including a capture. The text fixture shapes a line with Blend2D and compares OpenGL's masked output to direct Blend2D pixels within one level per channel.

With depth asked for, the suite draws the scenes again and a caller's own shader that tests depth, culls by facing and draws through indices. A package's drawer draws a mesh inline. Targets of a caller's own shape are drawn into and read back: a size, two colours, depth that is read, a target kept, and values past one; and a drawer's own target is shown at twice its size.

Linux ZTS with ext-parallel also runs four tests on a painting thread: the shared scenes and text, a shader set taken by promise, the drawer, and the drawer's own target. They skip on NTS and macOS. To check Mesa's software path on Linux, set `LIBGL_ALWAYS_SOFTWARE=1`.

# One window

Only with Angel's go-ahead, run `php -d memory_limit=128M vendor/bin/pest tests/Feature/OpenGLOnWindowTest.php` alone in the workbench with ext-glfw and a desktop session. Also load ext-appkit on macOS. GLFW creates a window with no client API. Topside attaches the measured native handle and the painter creates its own context. Check repeated presentation, re-preparation and release. Discard the workbench after testing.

# CI

The three Ubuntu 24.04 jobs use PHP 8.4, 8.5 and 8.6 NTS. Each extracts the signed APT packages for its PHP series into runner storage and verifies every module before Composer. CI uses surfaceless Mesa and published Topside dependencies.

A main push can reuse the latest successful default-branch push for the same workflow and exact commit only if the latest matching run succeeded. Missing or uncertain results run fresh tests. Pull requests and manual dispatches run the full matrix. Superseded runs cancel within each event and ref. Tag pushes skip tests.
