<?php

namespace Jovian\Graphics\OpenGL\Painting;

/**
 * What a painter draws into: a framebuffer of 4-sample colour and stencil renderbuffers, kept between
 * passes, and a framebuffer around the texture they resolve into, which is what is sampled, copied,
 * shown and read.
 */
final readonly class OpenGLTarget
{
    public function __construct(
        public int $width,
        public int $height,
        public int $drawn,
        public int $colour,
        public int $stencil,
        public int $resolved,
        public int $texture,
        public bool $shown = false,
    ) {}
}
