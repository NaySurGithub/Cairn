<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
	->setRiskyAllowed(true)
	->setIndent("\t")
	->setFinder(Finder::create()->in([__DIR__ . "/src", __DIR__ . "/tests"]))
	->setRules([
		"array_syntax" => ["syntax" => "short"],
		"binary_operator_spaces" => ["default" => "single_space"],
		"blank_line_after_namespace" => true,
		"blank_line_after_opening_tag" => true,
		"cast_spaces" => ["space" => "single"],
		"concat_space" => ["spacing" => "one"],
		"declare_strict_types" => true,
		"global_namespace_import" => ["import_constants" => true, "import_functions" => true, "import_classes" => null],
		"indentation_type" => true,
		"no_closing_tag" => true,
		"no_extra_blank_lines" => true,
		"no_trailing_whitespace" => true,
		"no_unused_imports" => true,
		"no_whitespace_in_blank_line" => true,
		"ordered_imports" => ["imports_order" => ["class", "function", "const"], "sort_algorithm" => "alpha"],
		"return_type_declaration" => ["space_before" => "one"],
		"single_blank_line_at_eof" => true,
		"single_import_per_statement" => true,
		"strict_param" => true
	]);
