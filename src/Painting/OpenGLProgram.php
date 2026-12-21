<?php

namespace Jovian\Graphics\OpenGL\Painting;

/**
 * A vertex and a fragment stage OpenGL compiled and linked, with its blocks and samplers told their
 * bindings.
 */
final readonly class OpenGLProgram
{
    public function __construct(
        public int $program,
    ) {}
}
