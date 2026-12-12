<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Form\Validator;

use PHPCensor\Form\Validator\Yaml;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function call_user_func_array;

/**
 * @internal
 */
#[CoversNothing]
class YamlValidatorTest extends TestCase
{
    #[DataProvider('provideYamlValidatorSuccessCases')]
    public function testYamlValidatorSuccess(string $value): void
    {
        $validator = new Yaml();
        $result = call_user_func_array($validator, [$value]);
        $this->assertTrue($result);
    }

    public static function provideYamlValidatorSuccessCases(): iterable
    {
        return [
            ["php-censor:\n    language: en\n    per_page: 10\n\n"],
            ["build_settings:\n  clone_depth: 1\n\nsetup:\n    composer:\n        action: \"install\"\n        directory: \"core/libraries\""],
            ['{  }'],
        ];
    }

    #[DataProvider('provideYamlValidatorFailCases')]
    public function testYamlValidatorFail(string $value): void
    {
        $this->expectException('Exception');
        $validator = new Yaml();
        call_user_func_array($validator, [$value]);
    }

    public static function provideYamlValidatorFailCases(): iterable
    {
        return [
            ["php-censor:\n    language: en\n   per_page: 10\n\n"],
            ["php-censor:\n\tlanguage: en\n    per_page: 10\n\n"],
            ["php-censor:\n\tlanguage: en\n\tper_page: 10\n\n"],
        ];
    }
}
