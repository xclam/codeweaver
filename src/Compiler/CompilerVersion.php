<?php

namespace WildFoundry\CodeWeaver\Compiler;

/**
 * Version of the compiler/generator set (CCT §7.2 compiler_hash).
 *
 * Bump this constant whenever a stub, a generator step or a code-generation
 * rule changes in a way that alters the generated output. Entities are then
 * fully recompiled even when their schema is unchanged.
 */
final class CompilerVersion
{
    public const VERSION = '1.3.1-fix-relation-binding';
}
