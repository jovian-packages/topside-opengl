<?php

namespace Jovian\Graphics\OpenGL\Tests\Fixtures;

use RuntimeException;
use Surface\Contracts\Painting\Shading\ShaderStage;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\ShaderCompiler;
use Surface\Contracts\Painting\Shading\ShaderConversion;

/** Compile the test suite's single-entry GLSL 450 stages where the painter runs. */
final class ReferenceCompiler implements ShaderCompiler
{
    public function __construct()
    {
        if (glslang_initialize_process() !== 1) {
            throw new RuntimeException('Cannot initialize glslang.');
        }
    }

    public function conversions(): array
    {
        return [
            new ShaderConversion('glsl', 'spirv'),
            new ShaderConversion('spirv', 'glsl-410'),
            new ShaderConversion('spirv', 'glsl-es-300'),
        ];
    }

    public function compile(ShaderSource $source, string $to): ShaderSource
    {
        return match ($to) {
            'spirv' => $this->spirv($source),
            'glsl-410', 'glsl-es-300' => $this->glsl($source, $to),
        };
    }

    private function spirv(ShaderSource $source): ShaderSource
    {
        $input = new \glslang_input_t();
        $input->language = GLSLANG_SOURCE_GLSL;
        $input->stage = $source->stage === ShaderStage::VERTEX ? GLSLANG_STAGE_VERTEX : GLSLANG_STAGE_FRAGMENT;
        $input->client = GLSLANG_CLIENT_VULKAN;
        $input->client_version = GLSLANG_TARGET_VULKAN_1_0;
        $input->target_language = GLSLANG_TARGET_SPV;
        $input->target_language_version = GLSLANG_TARGET_SPV_1_0;
        $input->code = $source->code;
        $input->default_version = 450;
        $input->default_profile = GLSLANG_NO_PROFILE;
        $input->messages = GLSLANG_MSG_SPV_RULES_BIT | GLSLANG_MSG_VULKAN_RULES_BIT;
        $input->resource = glslang_default_resource();
        $shader = glslang_shader_create($input) ?? throw new RuntimeException('Cannot create shader.');
        $program = null;

        try {
            if (!glslang_shader_preprocess($shader, $input) || !glslang_shader_parse($shader, $input)) {
                throw new RuntimeException(glslang_shader_get_info_log($shader));
            }
            $program = glslang_program_create();
            glslang_program_add_shader($program, $shader);
            if (!glslang_program_link($program, $input->messages)) {
                throw new RuntimeException(glslang_program_get_info_log($program));
            }
            glslang_program_SPIRV_generate($program, $input->stage);
            glslang_program_SPIRV_get($program, $words);
            if (!$words) {
                throw new RuntimeException(glslang_program_SPIRV_get_messages($program) ?: 'Empty SPIR-V module.');
            }

            return new ShaderSource('spirv', $source->stage, $words);
        } finally {
            if ($program) {
                glslang_program_delete($program);
            }
            glslang_shader_delete($shader);
        }
    }

    private function glsl(ShaderSource $source, string $to): ShaderSource
    {
        if (spvc_context_create($context) !== SPVC_SUCCESS) {
            throw new RuntimeException('Cannot create SPIRV-Cross context.');
        }

        try {
            $es = $to === 'glsl-es-300';
            if (spvc_context_parse_spirv($context, $source->code, intdiv(strlen($source->code), 4), $ir) !== SPVC_SUCCESS
                || spvc_context_create_compiler($context, SPVC_BACKEND_GLSL, $ir, SPVC_CAPTURE_MODE_TAKE_OWNERSHIP, $compiler) !== SPVC_SUCCESS
                || spvc_compiler_create_compiler_options($compiler, $options) !== SPVC_SUCCESS
                || spvc_compiler_options_set_uint($options, SPVC_COMPILER_OPTION_GLSL_VERSION, $es ? 300 : 410) !== SPVC_SUCCESS
                || spvc_compiler_options_set_bool($options, SPVC_COMPILER_OPTION_GLSL_ES, (int) $es) !== SPVC_SUCCESS
                || spvc_compiler_options_set_bool($options, SPVC_COMPILER_OPTION_GLSL_ENABLE_420PACK_EXTENSION, 0) !== SPVC_SUCCESS
                || spvc_compiler_options_set_bool($options, SPVC_COMPILER_OPTION_FIXUP_DEPTH_CONVENTION, 1) !== SPVC_SUCCESS
                || spvc_compiler_install_compiler_options($compiler, $options) !== SPVC_SUCCESS
                || spvc_compiler_compile($compiler, $code) !== SPVC_SUCCESS
                || spvc_compiler_create_shader_resources($compiler, $resources) !== SPVC_SUCCESS) {
                throw new RuntimeException(spvc_context_get_last_error_string($context));
            }

            // The reference shaders use uniform blocks and combined sampler2D uniforms.
            // Both GL dialects need their names to bind them after linking.
            $bindings = [];
            foreach ([SPVC_RESOURCE_TYPE_UNIFORM_BUFFER, SPVC_RESOURCE_TYPE_SAMPLED_IMAGE] as $type) {
                if (spvc_resources_get_resource_list_for_type($resources, $type, $list, $count) !== SPVC_SUCCESS) {
                    throw new RuntimeException(spvc_context_get_last_error_string($context));
                }
                foreach ($list ?? [] as $resource) {
                    $binding = spvc_compiler_get_decoration($compiler, $resource->id, 33); // SpvDecorationBinding
                    $bindings[$binding] = $resource->name;
                }
            }

            return new ShaderSource($to, $source->stage, $code, $source->entry, $bindings);
        } finally {
            spvc_context_destroy($context);
        }
    }

    public function refusal(): ?string
    {
        return null;
    }

    public function release(): void
    {
        glslang_finalize_process();
    }
}
