<?php

return [
    // The name the application's shader compilers know the context's shading language by: GLSL 4.10
    // for the OpenGL 4.1 core context macOS gives, GLSL ES 3.00 for the OpenGL ES context Linux gives.
    'language' => env('OPENGL_SHADING_LANGUAGE', PHP_OS_FAMILY === 'Darwin' ? 'glsl-410' : 'glsl-es-300'),
];
