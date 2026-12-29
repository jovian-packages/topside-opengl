<?php

namespace Jovian\Graphics\OpenGL\Painting;

/**
 * A target of a caller's own shape. With one sample its framebuffer is around the textures a later
 * draw reads: one for each colour and, when its depth is read, one for depth and stencil. With four
 * samples it is around renderbuffers, and a second framebuffer is around the texture its one colour
 * resolves into.
 */
final readonly class OpenGLShapedTarget
{
    /**
     * @param int $resolved the framebuffer around the resolve texture; 0 with one sample
     * @param list<int> $textures the texture a draw binds to read each colour
     * @param int $depth_texture the texture holding depth and stencil when depth is read; 0 when not
     * @param list<int> $renderbuffers every renderbuffer made for it
     */
    public function __construct(
        public int $width,
        public int $height,
        public int $samples,
        public bool $depth,
        public int $drawn,
        public int $resolved,
        public array $textures,
        public int $depth_texture,
        public array $renderbuffers,
    ) {}
}
