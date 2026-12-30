<?php

namespace Jovian\Graphics\OpenGL\Painting;

use Surface\Painting\Shading\ShaderDraw;
use Surface\Painting\Shading\ShaderPainter;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\MemorySpan;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Painting\Shading\Winding;
use Surface\Contracts\Painting\Shading\CullMode;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\DataFormat;
use Surface\Contracts\Painting\Shading\IndexFormat;
use Surface\Contracts\Painting\Shading\BlendFactor;
use Surface\Contracts\Painting\Shading\StencilMode;
use Surface\Contracts\Painting\Shading\DepthCompare;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\VertexFormat;
use Surface\Contracts\Painting\Shading\VertexLayout;
use Surface\Contracts\Painting\Shading\TargetShape;
use Surface\Contracts\Painting\Shading\TextureFormat;

/**
 * Paints with OpenGL: the hooks a shader painter asks for, written for the calls OpenGL 4.1 core and
 * OpenGL ES 3.0 share. It holds no shader. Every object it makes lives in the one context it makes
 * with its first target and keeps until it is released.
 *
 * Neither dialect has a binding qualifier, so a program's blocks and samplers are told their bindings
 * by the names its sources carry. OpenGL keeps no pipeline, so each draw sets the state it needs.
 */
class OpenGLPainter extends ShaderPainter
{
    private ?OpenGLContext $context = null;

    /** The target of the pass that is open. */
    private OpenGLTarget|OpenGLShapedTarget|null $target = null;

    /** The one vertex array a core context needs, and the attributes enabled on it. */
    private int $vertex_array = 0;

    /** @var list<int> */
    private array $enabled = [];

    /** A buffer for the vertices a draw brings itself, and one for a draw's block of values. */
    private int $stream = 0;
    private int $values = 0;

    /** @var array<string, int> sampler objects, by filter and spread */
    private array $samplers = [];

    /** @var array<int, int> the buffers kept mapped behind memory made for a frame, by address */
    private array $memories = [];

    /** Whether the application asked for depth, read once: depth is then cleared with colour and set for each draw. */
    private readonly bool $depth;

    public function __construct(
        string $name,
        OpenGLPaintingBridge $bridge,
        private readonly string $language,
    ) {
        parent::__construct($name, $bridge);

        $this->depth = $bridge->asksForDepth();
    }

    /**
     * OpenGL's one context is made for the place the painter was first prepared on, and every object
     * the painter made lives in it. Nothing of it can outlive the window, so leaving a surface
     * releases the painter whole: its shader sets are kept and compiled again when it is next
     * prepared, and what a caller uploaded has to be uploaded again.
     */
    public function leaveSurface(): bool
    {
        if (is_null($this->surface())) {
            return parent::leaveSurface();
        }

        $this->release();

        return true;
    }

    public function release(): static
    {
        parent::release();

        if (!is_null($this->context) && $this->context->current()) {
            if (!empty($this->samplers)) {
                glDeleteSamplers(count($this->samplers), array_values($this->samplers));
            }

            foreach (array_keys($this->memories) as $address) {
                $this->unmap($address);
            }

            glDeleteBuffers(2, [$this->stream, $this->values]);
            glDeleteVertexArrays(1, [$this->vertex_array]);
        }

        $this->context?->release();
        $this->context = null;
        $this->target = null;
        $this->samplers = [];
        $this->memories = [];
        $this->enabled = [];
        $this->vertex_array = 0;
        $this->stream = 0;
        $this->values = 0;

        return $this;
    }

    protected function language(): string
    {
        return $this->language;
    }

    /**
     * OpenGL's clip space has y up and its first row at the bottom. Drawing every frame turned over
     * puts the frame's top in the first row, where memory has it.
     */
    protected function clipSpaceYDown(): bool
    {
        return true;
    }

    /**
     * With every frame drawn turned over, a target is sampled as an image is.
     */
    protected function rendersBottomUp(): bool
    {
        return false;
    }

    protected function takesDrawState(): bool
    {
        return true;
    }

    /**
     * OpenGL clips depth from -1. A portable shader's 0 to 1 is mapped onto it by the compiler that
     * writes its GLSL; this is the space a shader written in GLSL by hand is clipped in.
     */
    protected function clipSpaceDepthFromZero(): bool
    {
        return false;
    }

    protected function compileShader(ShaderSource $vertex, ShaderSource $fragment): mixed
    {
        if (!$this->current()) {
            return null;
        }

        $stages = [];

        foreach ([[GL_VERTEX_SHADER, $vertex], [GL_FRAGMENT_SHADER, $fragment]] as [$type, $source]) {
            $shader = glCreateShader($type);
            glShaderSource($shader, 1, [$source->code], null);
            glCompileShader($shader);
            glGetShaderiv($shader, GL_COMPILE_STATUS, $compiled);

            if ($compiled !== GL_TRUE) {
                glGetShaderiv($shader, GL_INFO_LOG_LENGTH, $size);
                glGetShaderInfoLog($shader, max(1, (int) $size), $length, $log);
                $this->bridge->logFailure("Painter [{$this->name}] could not compile a {$source->stage->value} stage: ".trim((string) $log));
                glDeleteShader($shader);
                array_map(glDeleteShader(...), $stages);

                return null;
            }

            $stages[] = $shader;
        }

        $program = glCreateProgram();
        array_map(fn (int $shader) => glAttachShader($program, $shader), $stages);
        glLinkProgram($program);
        array_map(glDeleteShader(...), $stages);
        glGetProgramiv($program, GL_LINK_STATUS, $linked);

        if ($linked !== GL_TRUE) {
            glGetProgramiv($program, GL_INFO_LOG_LENGTH, $size);
            glGetProgramInfoLog($program, max(1, (int) $size), $length, $log);
            $this->bridge->logFailure("Painter [{$this->name}] could not link a program: ".trim((string) $log));
            glDeleteProgram($program);

            return null;
        }

        // A name one stage has and the linked program does not is a block or sampler that stage never reads.
        glUseProgram($program);

        foreach ($vertex->bindings + $fragment->bindings as $binding => $name) {
            $block = glGetUniformBlockIndex($program, $name);

            if ($block !== GL_INVALID_INDEX) {
                glUniformBlockBinding($program, $block, $binding);
            } elseif (($location = glGetUniformLocation($program, $name)) >= 0) {
                glUniform1i($location, $binding);
            }
        }

        return new OpenGLProgram($program);
    }

    protected function freeShader(mixed $program): void
    {
        if (($program instanceof OpenGLProgram) && $this->current()) {
            glDeleteProgram($program->program);
        }
    }

    protected function makeTarget(int $width, int $height, ?NativeHandle $handle, ?string $api): mixed
    {
        if (!is_null($api) && ($api !== 'opengl')) {
            $this->bridge->logFailure("Painter [{$this->name}] draws with OpenGL, not [{$api}].");

            return null;
        }

        $place = OpenGLContext::placeOf($handle);

        if (!is_null($this->context) && ($this->context->place !== $place)) {
            $this->bridge->logFailure(
                "Painter [{$this->name}] made its OpenGL context for [{$this->context->place}] and cannot draw on [{$place}]: release it and prepare it again.",
            );

            return null;
        }

        if (is_null($this->context)) {
            $refusal = null;
            $this->context = is_null($handle)
                ? OpenGLContext::offscreen($refusal)
                : OpenGLContext::onHandle($handle, $width, $height, $refusal);

            if (is_null($this->context)) {
                $this->bridge->logFailure("Painter [{$this->name}] could not make an OpenGL context: {$refusal}.");

                return null;
            }

            glGenVertexArrays(1, $arrays);
            glGenBuffers(2, $buffers);
            $this->vertex_array = $arrays[0];
            [$this->stream, $this->values] = $buffers;
        } elseif (!is_null($handle)) {
            $this->context->resized($width, $height);
        }

        return $this->current() ? $this->framebuffers($width, $height, !is_null($handle)) : null;
    }

    protected function freeFrameTarget(mixed $target): void
    {
        $this->freeOffscreen($target);
    }

    protected function makeOffscreen(int $width, int $height): mixed
    {
        return $this->current() ? $this->framebuffers($width, $height, false) : null;
    }

    protected function freeOffscreen(mixed $target): void
    {
        if (($target instanceof OpenGLTarget) && $this->current()) {
            glDeleteFramebuffers(2, [$target->drawn, $target->resolved]);
            glDeleteRenderbuffers(2, [$target->colour, $target->stencil]);
            glDeleteTextures(1, [$target->texture]);
        }
    }

    /**
     * The largest side is the smaller of what OpenGL holds in a texture and in a viewport. The most
     * colours is the fewest of what it attaches, what it writes in one draw, and the eight attachment
     * points it names.
     */
    protected function targetLimits(): array
    {
        if (!$this->current()) {
            return ['side' => 0, 'colors' => 0];
        }

        glGetIntegerv(GL_MAX_TEXTURE_SIZE, $texture);
        glGetIntegerv(GL_MAX_VIEWPORT_DIMS, $viewport);
        glGetIntegerv(GL_MAX_COLOR_ATTACHMENTS, $attached);
        glGetIntegerv(GL_MAX_DRAW_BUFFERS, $written);

        return [
            'side' => min($texture[0], $viewport[0], $viewport[1]),
            'colors' => min($attached[0], $written[0], count(self::attachments())),
        ];
    }

    /**
     * A texture for each colour in the format asked, and depth and stencil in a texture when the depth
     * is read and in a renderbuffer when not. With four samples the one colour and the depth and
     * stencil are renderbuffers, and the colour resolves into a texture at each pass's end. Null,
     * logged, when OpenGL calls a framebuffer incomplete: a format this context does not draw into.
     */
    protected function makeShapedTarget(TargetShape $shape): mixed
    {
        if (!$this->current()) {
            return null;
        }

        // What OpenGL calls each format: the texture's, the pixels', and their type.
        $formats = array_map(fn (TextureFormat $format): array => match ($format) {
            TextureFormat::BGRA_8 => [GL_RGBA8, GL_RGBA, GL_UNSIGNED_BYTE],
            TextureFormat::RGBA_16_FLOAT => [GL_RGBA16F, GL_RGBA, GL_HALF_FLOAT],
            TextureFormat::R_8 => [GL_R8, GL_RED, GL_UNSIGNED_BYTE],
        }, $shape->colors);
        $resolves = $shape->samples > 1;
        $count = count($formats);
        $this->drained('before a target was made');

        glGenFramebuffers($resolves ? 2 : 1, $framebuffers);
        glGenTextures($count + ($shape->reads_depth ? 1 : 0), $textures);
        $renderbuffers = [];
        $drawn = $framebuffers[0];
        $resolved = $framebuffers[1] ?? 0;
        $depth_texture = $shape->reads_depth ? $textures[$count] : 0;
        $colours = array_slice($textures, 0, $count);
        glBindBuffer(GL_PIXEL_UNPACK_BUFFER, 0);

        foreach ($formats as $index => [$internal, $pixels, $type]) {
            glBindTexture(GL_TEXTURE_2D, $colours[$index]);
            glTexImage2D(GL_TEXTURE_2D, 0, $internal, $shape->width, $shape->height, 0, $pixels, $type, null);
        }

        glBindFramebuffer(GL_FRAMEBUFFER, $drawn);

        if ($resolves) {
            glGenRenderbuffers(2, $renderbuffers);
            glBindRenderbuffer(GL_RENDERBUFFER, $renderbuffers[0]);
            glRenderbufferStorageMultisample(GL_RENDERBUFFER, $shape->samples, $formats[0][0], $shape->width, $shape->height);
            glBindRenderbuffer(GL_RENDERBUFFER, $renderbuffers[1]);
            glRenderbufferStorageMultisample(GL_RENDERBUFFER, $shape->samples, GL_DEPTH24_STENCIL8, $shape->width, $shape->height);
            glFramebufferRenderbuffer(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_RENDERBUFFER, $renderbuffers[0]);
            glFramebufferRenderbuffer(GL_FRAMEBUFFER, GL_DEPTH_STENCIL_ATTACHMENT, GL_RENDERBUFFER, $renderbuffers[1]);
        } else {
            foreach ($colours as $index => $texture) {
                glFramebufferTexture2D(GL_FRAMEBUFFER, self::attachments()[$index], GL_TEXTURE_2D, $texture, 0);
            }

            if ($shape->reads_depth) {
                glBindTexture(GL_TEXTURE_2D, $depth_texture);
                glTexImage2D(GL_TEXTURE_2D, 0, GL_DEPTH24_STENCIL8, $shape->width, $shape->height, 0, GL_DEPTH_STENCIL, GL_UNSIGNED_INT_24_8, null);
                glFramebufferTexture2D(GL_FRAMEBUFFER, GL_DEPTH_STENCIL_ATTACHMENT, GL_TEXTURE_2D, $depth_texture, 0);
            } else {
                glGenRenderbuffers(1, $renderbuffers);
                glBindRenderbuffer(GL_RENDERBUFFER, $renderbuffers[0]);
                glRenderbufferStorage(GL_RENDERBUFFER, GL_DEPTH24_STENCIL8, $shape->width, $shape->height);
                glFramebufferRenderbuffer(GL_FRAMEBUFFER, GL_DEPTH_STENCIL_ATTACHMENT, GL_RENDERBUFFER, $renderbuffers[0]);
            }

            // A draw writes every colour: its fragment output at location N goes to colour N.
            glDrawBuffers($count, array_slice(self::attachments(), 0, $count));
        }

        $complete = glCheckFramebufferStatus(GL_FRAMEBUFFER) === GL_FRAMEBUFFER_COMPLETE;

        if ($resolves) {
            glBindFramebuffer(GL_FRAMEBUFFER, $resolved);
            glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $colours[0], 0);
            $complete = $complete && (glCheckFramebufferStatus(GL_FRAMEBUFFER) === GL_FRAMEBUFFER_COMPLETE);
        }

        $results = new OpenGLShapedTarget($shape->width, $shape->height, $shape->samples, $shape->depth, $drawn, $resolved, $colours, $depth_texture, $renderbuffers);
        $complete = $this->drained('making a target') && $complete;

        if ($complete) {
            // A target starts with nothing in any colour, its stencil 0 and its depth at the far value.
            foreach (array_filter([$drawn, $resolved]) as $framebuffer) {
                glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer);
                glDisable(GL_SCISSOR_TEST);
                glColorMask(true, true, true, true);
                glStencilMask(0xFF);
                glClearColor(0.0, 0.0, 0.0, 0.0);
                glClearStencil(0);
                glClear($this->clearedBuffers(true));
            }
        } else {
            $names = implode(', ', array_map(fn (TextureFormat $format) => $format->name, $shape->colors));
            $this->bridge->logFailure("Painter [{$this->name}] could not make a {$shape->width} x {$shape->height} OpenGL target of [{$names}] with {$shape->samples} samples: this context does not draw into it.");
            $this->freeShapedTarget($results);
            $results = null;
        }

        // Making it bound its framebuffers: the pass that is open, if one is, draws into its own again.
        if (!is_null($this->target)) {
            glBindFramebuffer(GL_FRAMEBUFFER, $this->target->drawn);
        }

        return $results;
    }

    protected function freeShapedTarget(mixed $target): void
    {
        if (($target instanceof OpenGLShapedTarget) && $this->current()) {
            $framebuffers = array_values(array_filter([$target->drawn, $target->resolved]));
            $textures = array_values(array_filter([...$target->textures, $target->depth_texture]));
            glDeleteFramebuffers(count($framebuffers), $framebuffers);
            glDeleteTextures(count($textures), $textures);

            if (!empty($target->renderbuffers)) {
                glDeleteRenderbuffers(count($target->renderbuffers), $target->renderbuffers);
            }
        }
    }

    protected function shapedTargetColor(mixed $target, int $index): mixed
    {
        return ($target instanceof OpenGLShapedTarget) ? ($target->textures[$index] ?? null) : null;
    }

    /**
     * A texture of depth and stencil is read as its depth.
     */
    protected function shapedTargetDepth(mixed $target): mixed
    {
        return (($target instanceof OpenGLShapedTarget) && ($target->depth_texture !== 0)) ? $target->depth_texture : null;
    }

    protected function makeTexture(Image $image): mixed
    {
        if ($image->format() !== PixelFormat::ARGB8888) {
            $this->bridge->logFailure("Painter [{$this->name}] reads ARGB8888 images, not [{$image->format()->name}].");

            return null;
        }

        if (!$this->current()) {
            return null;
        }

        $memory = $image->memory();
        glGenTextures(1, $textures);
        glBindTexture(GL_TEXTURE_2D, $textures[0]);
        glBindBuffer(GL_PIXEL_UNPACK_BUFFER, 0);
        glPixelStorei(GL_UNPACK_ROW_LENGTH, intdiv($memory->pitch, 4));
        glTexImage2D(GL_TEXTURE_2D, 0, self::bgraTexture(), $image->width(), $image->height(), 0, self::bgra(), GL_UNSIGNED_BYTE, $memory->address);
        glPixelStorei(GL_UNPACK_ROW_LENGTH, 0);

        return $textures[0];
    }

    protected function freeTexture(mixed $texture): void
    {
        if (is_int($texture) && $this->current()) {
            glDeleteTextures(1, [$texture]);
        }
    }

    protected function makeMesh(string $data, VertexLayout $layout): mixed
    {
        return $this->buffer($data);
    }

    protected function makeMeshFrom(MemorySpan $data, VertexLayout $layout): mixed
    {
        return $this->buffer($data);
    }

    protected function freeMesh(mixed $mesh): void
    {
        if (is_int($mesh) && $this->current()) {
            glDeleteBuffers(1, [$mesh]);
        }
    }

    protected function makeIndices(string|MemorySpan $data, IndexFormat $format): mixed
    {
        return $this->buffer($data);
    }

    protected function freeIndices(mixed $indices): void
    {
        $this->freeMesh($indices);
    }

    protected function writeMesh(mixed $mesh, string|MemorySpan $data, int $offset): bool
    {
        return $this->writeBuffer($mesh, $data, $offset);
    }

    protected function writeIndices(mixed $indices, string|MemorySpan $data, int $offset): bool
    {
        return $this->writeBuffer($indices, $data, $offset);
    }

    protected function dataSide(): int
    {
        return $this->targetLimits()['side'];
    }

    /**
     * OpenGL copies the rows from the string or from the span's address.
     */
    protected function makeData(string|MemorySpan $bytes, DataFormat $format, int $width, int $height): mixed
    {
        if (!$this->current()) {
            return null;
        }

        [$held_as, $elements, $type] = self::dataFormat($format);
        glGenTextures(1, $textures);
        glBindTexture(GL_TEXTURE_2D, $textures[0]);
        $this->packed(fn () => glTexImage2D(
            GL_TEXTURE_2D, 0, $held_as, $width, $height, 0, $elements, $type, ($bytes instanceof MemorySpan) ? $bytes->address : $bytes,
        ));

        if (!$this->drained('uploading data')) {
            glDeleteTextures(1, $textures);

            return null;
        }

        return $textures[0];
    }

    /**
     * OpenGL keeps the write in order with the draws around it.
     */
    protected function writeData(mixed $native, string|MemorySpan $bytes, DataFormat $format, int $width, int $row, int $rows): bool
    {
        if (!is_int($native) || !$this->current()) {
            return false;
        }

        [, $elements, $type] = self::dataFormat($format);
        glBindTexture(GL_TEXTURE_2D, $native);
        $this->packed(fn () => glTexSubImage2D(
            GL_TEXTURE_2D, 0, 0, $row, $width, $rows, $elements, $type, ($bytes instanceof MemorySpan) ? $bytes->address : $bytes,
        ));

        return $this->drained('writing data');
    }

    protected function freeData(mixed $native): void
    {
        $this->freeTexture($native);
    }

    /**
     * Memory of the painter's own is a buffer kept mapped for as long as it is lent. It is never bound
     * while a frame is read, so OpenGL writes it as the client memory it is.
     */
    protected function makeMemory(int $width, int $height): ?PixelMemory
    {
        if (!$this->current()) {
            return null;
        }

        $bytes = $width * $height * 4;
        glGenBuffers(1, $buffers);
        glBindBuffer(GL_PIXEL_PACK_BUFFER, $buffers[0]);
        glBufferData(GL_PIXEL_PACK_BUFFER, $bytes, null, GL_STREAM_READ);
        $address = glMapBufferRange(GL_PIXEL_PACK_BUFFER, 0, $bytes, GL_MAP_READ_BIT | GL_MAP_WRITE_BIT);
        glBindBuffer(GL_PIXEL_PACK_BUFFER, 0);

        if ($address === 0) {
            glDeleteBuffers(1, $buffers);
            $this->bridge->logFailure("Painter [{$this->name}] could not map {$bytes} bytes of OpenGL memory for its frames.");

            return null;
        }

        $this->memories[$address] = $buffers[0];

        return new PixelMemory($address, $width * 4);
    }

    protected function freeMemory(PixelMemory $memory): void
    {
        if (isset($this->memories[$memory->address]) && $this->current()) {
            $this->unmap($memory->address);
        }
    }

    protected function beginPass(mixed $target, array $clear): bool
    {
        if (!(($target instanceof OpenGLTarget) || ($target instanceof OpenGLShapedTarget)) || !$this->current()) {
            $this->bridge->logFailure("Painter [{$this->name}] could not open an OpenGL pass: its context is gone.");

            return false;
        }

        $this->target = $target;
        glBindFramebuffer(GL_FRAMEBUFFER, $target->drawn);
        glViewport(0, 0, $target->width, $target->height);
        glDisable(GL_DEPTH_TEST);
        glDisable(GL_CULL_FACE);

        if (!empty($clear)) {
            glColorMask(true, true, true, true);
            glStencilMask(0xFF);
            glClearColor(0.0, 0.0, 0.0, 0.0);
            glClearStencil(0);
            $cleared = $this->clearedBuffers(($target instanceof OpenGLShapedTarget) ? $target->depth : $this->depth);
            glEnable(GL_SCISSOR_TEST);

            foreach ($clear as $area) {
                $region = self::region($area, $target->width, $target->height);

                if (!is_null($region)) {
                    glScissor(...$region);
                    glClear($cleared);
                }
            }
        }

        return true;
    }

    /**
     * Resolves the samples into the texture that is sampled, copied, shown and read.
     */
    protected function endPass(): void
    {
        $target = $this->target;
        $this->target = null;

        if (is_null($target) || !$this->current()) {
            return;
        }

        glDisable(GL_SCISSOR_TEST);

        // With one sample a target of a caller's shape was drawn straight into the textures that are read.
        if ($target->resolved === 0) {
            return;
        }

        glBindFramebuffer(GL_READ_FRAMEBUFFER, $target->drawn);
        glBindFramebuffer(GL_DRAW_FRAMEBUFFER, $target->resolved);
        glBlitFramebuffer(0, 0, $target->width, $target->height, 0, 0, $target->width, $target->height, GL_COLOR_BUFFER_BIT, GL_NEAREST);
    }

    protected function drawMesh(ShaderDraw $draw): void
    {
        $target = $this->target;

        if (is_null($target) || !($draw->program instanceof OpenGLProgram)) {
            return;
        }

        $scissor = is_null($draw->scissor) ? [0, 0, $target->width, $target->height] : self::region($draw->scissor, $target->width, $target->height);

        if (is_null($scissor)) {
            return;
        }

        glUseProgram($draw->program->program);
        glEnable(GL_SCISSOR_TEST);
        glScissor(...$scissor);
        glEnable(GL_BLEND);
        glBlendFuncSeparate(
            self::factor($draw->color_source),
            self::factor($draw->color_target),
            self::factor($draw->alpha_source),
            self::factor($draw->alpha_target),
        );
        glColorMask($draw->writes_color, $draw->writes_color, $draw->writes_color, $draw->writes_color);
        $this->setStencil($draw->stencil);
        $this->setDepth($draw);
        $this->setFacing($draw);
        $this->bindValues($draw->values);
        $this->bindTextures($draw->textures);
        $start = $this->bindVertices($draw);

        if (is_int($draw->indices) && !is_null($draw->index_format)) {
            glBindBuffer(GL_ELEMENT_ARRAY_BUFFER, $draw->indices);
            glDrawElementsInstanced(
                GL_TRIANGLES,
                $draw->count,
                ($draw->index_format === IndexFormat::UINT_16) ? GL_UNSIGNED_SHORT : GL_UNSIGNED_INT,
                $draw->first * $draw->index_format->bytes(),
                $draw->instances,
            );

            return;
        }

        glDrawArraysInstanced($draw->strip ? GL_TRIANGLE_STRIP : GL_TRIANGLES, $start, $draw->count, $draw->instances);
    }

    /**
     * A copy is only ever read afterwards, so the source's samples are resolved into the copy's
     * texture and its own samples are left as they are.
     */
    protected function copyTarget(mixed $from, mixed $into, array $areas): void
    {
        if (!($from instanceof OpenGLTarget) || !($into instanceof OpenGLTarget) || !$this->current()) {
            return;
        }

        glDisable(GL_SCISSOR_TEST);
        glBindFramebuffer(GL_READ_FRAMEBUFFER, $from->drawn);
        glBindFramebuffer(GL_DRAW_FRAMEBUFFER, $into->resolved);

        foreach ($areas as $area) {
            $region = self::region($area, min($from->width, $into->width), min($from->height, $into->height));

            if (!is_null($region)) {
                [$x, $y, $width, $height] = $region;
                glBlitFramebuffer($x, $y, $x + $width, $y + $height, $x, $y, $x + $width, $y + $height, GL_COLOR_BUFFER_BIT, GL_NEAREST);
            }
        }
    }

    /**
     * The window's own framebuffer has its first row at the bottom, so the rows are turned back over
     * as the frame is copied into it.
     */
    protected function show(mixed $target): bool
    {
        if (!($target instanceof OpenGLTarget) || !$this->current() || !$this->context->drawsOnWindow()) {
            $this->bridge->logFailure("Painter [{$this->name}] has no window to show its frame on.");

            return false;
        }

        glDisable(GL_SCISSOR_TEST);
        glBindFramebuffer(GL_READ_FRAMEBUFFER, $target->resolved);
        glBindFramebuffer(GL_DRAW_FRAMEBUFFER, 0);
        glBlitFramebuffer(0, 0, $target->width, $target->height, 0, $target->height, $target->width, 0, GL_COLOR_BUFFER_BIT, GL_NEAREST);

        if (!$this->context->swap() || !$this->drained('showing a frame')) {
            $this->bridge->logFailure("Painter [{$this->name}] could not show its frame on the window.");

            return false;
        }

        return true;
    }

    protected function readInto(mixed $target, PixelMemory $memory, array $areas): bool
    {
        if (!($target instanceof OpenGLTarget) || !$this->current()) {
            return false;
        }

        glBindFramebuffer(GL_READ_FRAMEBUFFER, $target->resolved);
        glBindBuffer(GL_PIXEL_PACK_BUFFER, 0);
        glPixelStorei(GL_PACK_ROW_LENGTH, intdiv($memory->pitch, 4));

        foreach ($areas as $area) {
            $region = self::region($area, $target->width, $target->height);

            if (!is_null($region)) {
                [$x, $y, $width, $height] = $region;
                glReadPixels($x, $y, $width, $height, self::bgra(), GL_UNSIGNED_BYTE, $memory->address + ($y * $memory->pitch) + ($x * 4));
            }
        }

        glPixelStorei(GL_PACK_ROW_LENGTH, 0);

        return $this->drained('reading a frame');
    }

    private function current(): bool
    {
        return !is_null($this->context) && $this->context->current();
    }

    /**
     * The 4-sample colour and stencil a pass draws into, and the texture they resolve into; null,
     * logged, when OpenGL calls either framebuffer incomplete.
     */
    private function framebuffers(int $width, int $height, bool $shown): ?OpenGLTarget
    {
        glGenRenderbuffers(2, $renderbuffers);
        glGenFramebuffers(2, $framebuffers);
        glGenTextures(1, $textures);
        [$colour, $stencil] = $renderbuffers;
        [$drawn, $resolved] = $framebuffers;

        glBindRenderbuffer(GL_RENDERBUFFER, $colour);
        glRenderbufferStorageMultisample(GL_RENDERBUFFER, 4, GL_RGBA8, $width, $height);
        glBindRenderbuffer(GL_RENDERBUFFER, $stencil);
        glRenderbufferStorageMultisample(GL_RENDERBUFFER, 4, GL_DEPTH24_STENCIL8, $width, $height);
        glBindFramebuffer(GL_FRAMEBUFFER, $drawn);
        glFramebufferRenderbuffer(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_RENDERBUFFER, $colour);
        glFramebufferRenderbuffer(GL_FRAMEBUFFER, GL_DEPTH_STENCIL_ATTACHMENT, GL_RENDERBUFFER, $stencil);
        $complete = glCheckFramebufferStatus(GL_FRAMEBUFFER) === GL_FRAMEBUFFER_COMPLETE;

        glBindTexture(GL_TEXTURE_2D, $textures[0]);
        glBindBuffer(GL_PIXEL_UNPACK_BUFFER, 0);
        glTexImage2D(GL_TEXTURE_2D, 0, GL_RGBA8, $width, $height, 0, GL_RGBA, GL_UNSIGNED_BYTE, null);
        glBindFramebuffer(GL_FRAMEBUFFER, $resolved);
        glFramebufferTexture2D(GL_FRAMEBUFFER, GL_COLOR_ATTACHMENT0, GL_TEXTURE_2D, $textures[0], 0);
        $complete = $complete && (glCheckFramebufferStatus(GL_FRAMEBUFFER) === GL_FRAMEBUFFER_COMPLETE);
        $results = new OpenGLTarget($width, $height, $drawn, $colour, $stencil, $resolved, $textures[0], $shown);

        if (!$complete) {
            $this->bridge->logFailure("Painter [{$this->name}] could not make a {$width} x {$height} OpenGL target with 4 samples.");
            $this->freeOffscreen($results);

            return null;
        }

        // A target starts transparent, with its stencil 0 and any depth at the far value, as every pass expects to find it.
        foreach ([$drawn, $resolved] as $framebuffer) {
            glBindFramebuffer(GL_FRAMEBUFFER, $framebuffer);
            glDisable(GL_SCISSOR_TEST);
            glColorMask(true, true, true, true);
            glStencilMask(0xFF);
            glClearColor(0.0, 0.0, 0.0, 0.0);
            glClearStencil(0);
            glClear($this->clearedBuffers($this->depth));
        }

        return $results;
    }

    private function unmap(int $address): void
    {
        glBindBuffer(GL_PIXEL_PACK_BUFFER, $this->memories[$address]);
        glUnmapBuffer(GL_PIXEL_PACK_BUFFER);
        glBindBuffer(GL_PIXEL_PACK_BUFFER, 0);
        glDeleteBuffers(1, [$this->memories[$address]]);
        unset($this->memories[$address]);
    }

    /**
     * A buffer holding a copy of the data, which OpenGL reads from the string or from the span's
     * address. It is filled as a vertex buffer whatever it is for: an index buffer's own binding
     * belongs to the vertex array, and a buffer keeps no kind.
     */
    private function buffer(string|MemorySpan $data): ?int
    {
        if (!$this->current()) {
            return null;
        }

        glGenBuffers(1, $buffers);
        glBindBuffer(GL_ARRAY_BUFFER, $buffers[0]);
        glBufferData(
            GL_ARRAY_BUFFER,
            is_string($data) ? strlen($data) : $data->length,
            is_string($data) ? $data : $data->address,
            GL_STATIC_DRAW,
        );

        return $buffers[0];
    }

    /**
     * OpenGL keeps the write in order with the draws around it.
     */
    private function writeBuffer(mixed $buffer, string|MemorySpan $data, int $offset): bool
    {
        if (!is_int($buffer) || !$this->current()) {
            return false;
        }

        glBindBuffer(GL_ARRAY_BUFFER, $buffer);
        glBufferSubData(
            GL_ARRAY_BUFFER,
            $offset,
            is_string($data) ? strlen($data) : $data->length,
            is_string($data) ? $data : $data->address,
        );

        return true;
    }

    /**
     * Uploads rows that follow one another with nothing between them: OpenGL otherwise takes each to
     * begin at a multiple of four bytes.
     */
    private function packed(callable $upload): void
    {
        glBindBuffer(GL_PIXEL_UNPACK_BUFFER, 0);
        glPixelStorei(GL_UNPACK_ALIGNMENT, 1);
        $upload();
        glPixelStorei(GL_UNPACK_ALIGNMENT, 4);
    }

    /**
     * How data is held, and the order and type of the bytes it is given as.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function dataFormat(DataFormat $format): array
    {
        return match ($format) {
            DataFormat::UBYTE => [GL_R8UI, GL_RED_INTEGER, GL_UNSIGNED_BYTE],
            DataFormat::UBYTE_4 => [GL_RGBA8UI, GL_RGBA_INTEGER, GL_UNSIGNED_BYTE],
            DataFormat::SHORT => [GL_R16I, GL_RED_INTEGER, GL_SHORT],
        };
    }

    /**
     * What a clear clears: depth with the rest when the application asked for it, and the mask then
     * lets it be written. A context starts with a clear depth of 1, the far value, and this one is the
     * painter's own.
     */
    private function clearedBuffers(bool $depth): int
    {
        if (!$depth) {
            return GL_COLOR_BUFFER_BIT | GL_STENCIL_BUFFER_BIT;
        }

        glDepthMask(true);

        return GL_COLOR_BUFFER_BIT | GL_STENCIL_BUFFER_BIT | GL_DEPTH_BUFFER_BIT;
    }

    /**
     * OpenGL writes depth only where it tests it, so a draw that writes and compares nothing is tested
     * with ALWAYS.
     */
    private function setDepth(ShaderDraw $draw): void
    {
        // A target of a caller's shape has depth of its own, whatever the frame has.
        $has_depth = ($this->target instanceof OpenGLShapedTarget) ? $this->target->depth : $this->depth;

        if (!$has_depth || (($draw->depth === DepthCompare::ALWAYS) && !$draw->writes_depth)) {
            glDisable(GL_DEPTH_TEST);

            return;
        }

        glEnable(GL_DEPTH_TEST);
        glDepthMask($draw->writes_depth);
        glDepthFunc(match ($draw->depth) {
            DepthCompare::ALWAYS => GL_ALWAYS,
            DepthCompare::NEVER => GL_NEVER,
            DepthCompare::LESS => GL_LESS,
            DepthCompare::LESS_OR_EQUAL => GL_LEQUAL,
            DepthCompare::EQUAL => GL_EQUAL,
            DepthCompare::NOT_EQUAL => GL_NOTEQUAL,
            DepthCompare::GREATER_OR_EQUAL => GL_GEQUAL,
            DepthCompare::GREATER => GL_GREATER,
        });
    }

    /**
     * A frame is drawn turned over, so what runs counter-clockwise in the picture runs clockwise for
     * OpenGL. A draw that culls nothing keeps OpenGL's own default, which the stencil's two faces go by.
     */
    private function setFacing(ShaderDraw $draw): void
    {
        if ($draw->cull === CullMode::NONE) {
            glDisable(GL_CULL_FACE);
            glFrontFace(GL_CCW);

            return;
        }

        glEnable(GL_CULL_FACE);
        glCullFace(($draw->cull === CullMode::BACK) ? GL_BACK : GL_FRONT);
        glFrontFace(($draw->front === Winding::COUNTER_CLOCKWISE) ? GL_CW : GL_CCW);
    }

    private function setStencil(StencilMode $mode): void
    {
        if ($mode === StencilMode::NONE) {
            glDisable(GL_STENCIL_TEST);

            return;
        }

        glEnable(GL_STENCIL_TEST);
        glStencilMask(0xFF);

        [$compare, $front, $back] = match ($mode) {
            StencilMode::NON_ZERO => [GL_ALWAYS, GL_INCR_WRAP, GL_DECR_WRAP],
            StencilMode::EVEN_ODD => [GL_ALWAYS, GL_INVERT, GL_INVERT],
            StencilMode::COVER => [GL_NOTEQUAL, GL_ZERO, GL_ZERO],
        };

        glStencilFunc($compare, 0, 0xFF);
        glStencilOpSeparate(GL_FRONT, GL_KEEP, GL_KEEP, $front);
        glStencilOpSeparate(GL_BACK, GL_KEEP, GL_KEEP, $back);
    }

    /**
     * The block's bytes in the painter's uniform buffer, at binding point 0.
     */
    private function bindValues(string $values): void
    {
        $length = strlen($values);

        if ($length > 0) {
            glBindBuffer(GL_UNIFORM_BUFFER, $this->values);
            glBufferData(GL_UNIFORM_BUFFER, $length, $values, GL_STREAM_DRAW);
            glBindBufferRange(GL_UNIFORM_BUFFER, 0, $this->values, 0, $length);
        }
    }

    /**
     * @param array<int, array{0: mixed, 1: ImageFilter, 2: Spread}> $textures
     */
    private function bindTextures(array $textures): void
    {
        foreach ($textures as $binding => [$native, $filter, $spread]) {
            glActiveTexture(GL_TEXTURE0 + $binding);
            glBindTexture(GL_TEXTURE_2D, ($native instanceof OpenGLTarget) ? $native->texture : (int) $native);
            glBindSampler($binding, $this->sampler($filter, $spread));
        }
    }

    /**
     * Points the layout's attributes into the draw's vertex data, and answers the vertex it starts
     * at. A mesh that steps by instance starts at its first record through the attributes' offset,
     * since neither dialect has a base instance.
     */
    private function bindVertices(ShaderDraw $draw): int
    {
        glBindVertexArray($this->vertex_array);

        foreach ($this->enabled as $location) {
            glDisableVertexAttribArray($location);
            glVertexAttribDivisor($location, 0);
        }

        $this->enabled = [];
        $layout = $draw->layout;

        if (is_null($layout)) {
            return $draw->first;
        }

        $instanced = $layout->step === VertexStep::INSTANCE;
        $base = 0;

        if (is_int($draw->mesh)) {
            glBindBuffer(GL_ARRAY_BUFFER, $draw->mesh);
            $base = $instanced ? $draw->first * $layout->stride : 0;
        } elseif ($draw->vertices !== '') {
            glBindBuffer(GL_ARRAY_BUFFER, $this->stream);
            glBufferData(GL_ARRAY_BUFFER, strlen($draw->vertices), $draw->vertices, GL_STREAM_DRAW);
        } else {
            return $draw->first;
        }

        foreach ($layout->attributes as $attribute) {
            glEnableVertexAttribArray($attribute->location);
            $offset = $base + $attribute->offset;

            match ($attribute->format) {
                VertexFormat::FLOAT => glVertexAttribPointer($attribute->location, 1, GL_FLOAT, false, $layout->stride, $offset),
                VertexFormat::FLOAT_2 => glVertexAttribPointer($attribute->location, 2, GL_FLOAT, false, $layout->stride, $offset),
                VertexFormat::FLOAT_3 => glVertexAttribPointer($attribute->location, 3, GL_FLOAT, false, $layout->stride, $offset),
                VertexFormat::FLOAT_4 => glVertexAttribPointer($attribute->location, 4, GL_FLOAT, false, $layout->stride, $offset),
                VertexFormat::UBYTE_4_NORMALIZED => glVertexAttribPointer($attribute->location, 4, GL_UNSIGNED_BYTE, true, $layout->stride, $offset),
                VertexFormat::UINT => glVertexAttribIPointer($attribute->location, 1, GL_UNSIGNED_INT, $layout->stride, $offset),
            };

            glVertexAttribDivisor($attribute->location, $instanced ? 1 : 0);
            $this->enabled[] = $attribute->location;
        }

        return $instanced ? 0 : $draw->first;
    }

    private function sampler(ImageFilter $filter, Spread $spread): int
    {
        $key = "{$filter->name}:{$spread->name}";

        if (!isset($this->samplers[$key])) {
            $sampled = ($filter === ImageFilter::NEAREST) ? GL_NEAREST : GL_LINEAR;
            $wrap = match ($spread) {
                Spread::PAD => GL_CLAMP_TO_EDGE,
                Spread::REPEAT => GL_REPEAT,
                Spread::REFLECT => GL_MIRRORED_REPEAT,
            };
            glGenSamplers(1, $samplers);
            glSamplerParameteri($samplers[0], GL_TEXTURE_MIN_FILTER, $sampled);
            glSamplerParameteri($samplers[0], GL_TEXTURE_MAG_FILTER, $sampled);
            glSamplerParameteri($samplers[0], GL_TEXTURE_WRAP_S, $wrap);
            glSamplerParameteri($samplers[0], GL_TEXTURE_WRAP_T, $wrap);
            $this->samplers[$key] = $samplers[0];
        }

        return $this->samplers[$key];
    }

    /**
     * Reads OpenGL's errors until none is left; false, with each logged, when there was one.
     */
    private function drained(string $doing): bool
    {
        $results = true;

        for ($i = 0; ($i < 16) && (($error = glGetError()) !== GL_NO_ERROR); $i++) {
            $results = false;
            $this->bridge->logFailure("Painter [{$this->name}] had OpenGL report error 0x".dechex($error)." while {$doing}.");
        }

        return $results;
    }

    /**
     * An area in whole pixels, cut to a target of this size, as x, y, width and height; null when
     * nothing of it is inside. Frames are drawn turned over, so a row's number is OpenGL's own.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private static function region(Rect $area, int $width, int $height): ?array
    {
        $left = max(0, (int) floor($area->x));
        $top = max(0, (int) floor($area->y));
        $right = min($width, (int) ceil($area->x + $area->width));
        $bottom = min($height, (int) ceil($area->y + $area->height));

        return (($right > $left) && ($bottom > $top)) ? [$left, $top, $right - $left, $bottom - $top] : null;
    }

    /**
     * The attachment point of each colour a target holds, in order.
     *
     * @return list<int>
     */
    private static function attachments(): array
    {
        return [
            GL_COLOR_ATTACHMENT0, GL_COLOR_ATTACHMENT1, GL_COLOR_ATTACHMENT2, GL_COLOR_ATTACHMENT3,
            GL_COLOR_ATTACHMENT4, GL_COLOR_ATTACHMENT5, GL_COLOR_ATTACHMENT6, GL_COLOR_ATTACHMENT7,
        ];
    }

    /**
     * The name the dialect gives BGRA bytes, which are ARGB8888's on a little-endian machine.
     */
    private static function bgra(): int
    {
        return OpenGLContext::onDarwin() ? GL_BGRA : GL_BGRA_EXT;
    }

    /**
     * The internal format of a texture uploaded from BGRA bytes: OpenGL ES's extension rules it is
     * BGRA too.
     */
    private static function bgraTexture(): int
    {
        return OpenGLContext::onDarwin() ? GL_RGBA8 : GL_BGRA_EXT;
    }

    private static function factor(BlendFactor $factor): int
    {
        return match ($factor) {
            BlendFactor::ZERO => GL_ZERO,
            BlendFactor::ONE => GL_ONE,
            BlendFactor::SRC_ALPHA => GL_SRC_ALPHA,
            BlendFactor::ONE_MINUS_SRC_ALPHA => GL_ONE_MINUS_SRC_ALPHA,
            BlendFactor::ONE_MINUS_SRC_COLOR => GL_ONE_MINUS_SRC_COLOR,
        };
    }
}
