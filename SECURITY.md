# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories; fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Report it privately through GitHub: the **Report a vulnerability** button on this repository's
**Security** tab. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development. Before 1.0 there is no response-time commitment.

## Security model

- **Shaders.** The OpenGL driver compiles the GLSL supplied by application shader sets or configured compilers. Treat sources and compiler configuration as trusted application inputs. This package provides no sandbox for shaders.
- **Mesh memory.** A mesh or index set given as a span is read from the address and for the length the caller supplies, once, as it is uploaded. Keep that memory valid until the call returns, and take addresses only from this process.
- **Pixel memory.** OpenGL reads and writes using the caller's addresses, dimensions and pitch. Validate buffer sizes and keep borrowed memory alive until the target is released. A mapped buffer lent by the painter is valid until the painter is prepared again or released.
- **Window handles.** Keep the native window, view or surface alive while the painter uses it. The painter creates its own context. Only use handles from the current process.
- **Mesh data.** Topside checks strides and whole records. Match the vertex layout, uniform block sizes and sampler bindings to the shader.
- **Reports.** Include PHP and extension versions, operating system, driver, GLSL dialect, target type and route. Replace private shaders or captured pixels with a minimal shareable example.
