<?php

namespace MUCRM\engine\support\styler;

use PhpCsFixer\{Config, Finder};

/**
 * The MUCRM code style, for PHP CS Fixer (friendsofphp/php-cs-fixer), a tool that formats PHP files.
 *
 *   // .php-cs-fixer.php at the project root
 *   return \MUCRM\engine\support\styler\rules::get();
 */
class rules
{
    /**
     * Returns the settings for the tool: the rules and the .php files in the current directory (except vendor,
     * storage, and public).
     */
    public static function get(): Config
    {
        $finder = Finder::create()
            ->in(getcwd())
            ->exclude([
                'vendor',
                'storage',
                'storage/cache',
                'public',
            ])
            ->name('*.php')
            ->ignoreDotFiles(true)
            ->ignoreVCS(true);

        return (new Config())
            ->setRules([
                '@PSR12'                      => true,
                'group_import'                => true,
                'single_import_per_statement' => false,
                'no_unused_imports'           => true,
                'array_indentation'           => true,
                'array_syntax'                => ['syntax' => 'short'],
                'binary_operator_spaces'      => [
                    'default'   => 'single_space',
                    'operators' => [
                        '='  => 'align_single_space_minimal',
                        '+=' => 'align_single_space_minimal',
                        '-=' => 'align_single_space_minimal',
                        '=>' => 'align_single_space_minimal',
                    ],
                ],
                'blank_line_after_namespace'   => true,
                'blank_line_after_opening_tag' => false,
                'class_attributes_separation'  => [
                    'elements' => ['property' => 'one'],
                ],
                'concat_space'                                => ['spacing' => 'one'],
                'declare_equal_normalize'                     => ['space' => 'single'],
                'elseif'                                      => false,
                'encoding'                                    => true,
                'indentation_type'                            => true,
                'no_useless_else'                             => false,
                'no_useless_return'                           => true,
                'ordered_imports'                             => true,
                'ternary_operator_spaces'                     => true,
                'no_extra_blank_lines'                        => true,
                'no_multiline_whitespace_around_double_arrow' => true,
                'multiline_whitespace_before_semicolons'      => true,
                'no_singleline_whitespace_before_semicolons'  => true,
                'no_spaces_around_offset'                     => true,
                'ternary_to_null_coalescing'                  => true,
                'whitespace_after_comma_in_array'             => true,
                'trim_array_spaces'                           => true,
                'trailing_comma_in_multiline'                 => true,
                'unary_operator_spaces'                       => true,
                'blank_line_before_statement'                 => [
                    'statements' => [
                        'break',
                        'continue',
                        'declare',
                        'return',
                        'throw',
                        'try',
                        'do',
                        'exit',
                        'for',
                        'foreach',
                        'if',
                        'include',
                        'include_once',
                        'require',
                        'require_once',
                    ],
                ],
            ])
            ->setFinder($finder)
            ->setUsingCache(true)
            ->setRiskyAllowed(true)
            ->setCacheFile(getcwd() . '/storage/framework/.mucrm-style.cache');
    }
}

return Rules::get();
