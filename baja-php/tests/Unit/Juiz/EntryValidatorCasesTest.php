<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Juiz;

use Baja\Juiz\EntryValidator;
use Baja\Model\Prova;
use Baja\Notas\ScoreSheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The server and the browser agree on every rule of the score form.
 *
 * The app checks a value on the phone, so that the judge sees a problem at
 * once and also without signal. The server checks it again. If the two
 * disagreed, a save that looked right on the phone would come back refused,
 * maybe an hour later, or the phone would refuse a good one.
 *
 * So both are tested with the same list, tests/fixtures/score-form-cases.json.
 * The browser's half is baja-web/src/lib/screens/notas/scoreForm.spec.ts.
 * Each case is a prova's fields, what was typed and which fields are refused.
 */
final class EntryValidatorCasesTest extends TestCase
{
    public static function cases(): iterable
    {
        $file = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/fixtures/score-form-cases.json'), true);
        foreach ($file['cases'] as $number => $case) {
            yield "$number: {$case['why']}" => [$case];
        }
    }

    #[DataProvider('cases')]
    public function testTheServerRefusesTheListedFields(array $case): void
    {
        $prova = new Prova();
        $prova->setParams(json_decode((string)json_encode(array_filter(['type' => $case['type'] ?? null, 'inputs' => $case['inputs']]))));
        $fields = $prova->getParamsInputs();
        $validator = $prova->isRolling() ? EntryValidator::forRolling($fields) : EntryValidator::forEntry($fields);

        $wrong = array_map('strval', array_keys($validator->errors($case['values'])));

        sort($wrong);
        $this->assertSame($case['wrong'], $wrong);
    }

    /**
     * The browser gets the fields from the API, already prepared. Its test
     * cannot call PHP, so what PHP gives for each case is written down in
     * score-form-fields.json. This test fails when that file is out of date.
     */
    public function testTheFieldsTheBrowserIsTestedWithAreTheRealOnes(): void
    {
        $forms = [];
        foreach (self::cases() as [$case]) {
            $prova = new Prova();
            $prova->setParams(json_decode((string)json_encode(array_filter(['type' => $case['type'] ?? null, 'inputs' => $case['inputs']]))));
            $forms[] = ScoreSheet::form($prova, []);
        }
        $right = json_encode($forms, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $file = dirname(__DIR__, 2) . '/fixtures/score-form-fields.json';

        if (getenv('WRITE_SCORE_FORM_FIELDS') === '1') {
            file_put_contents($file, $right);
        }
        $this->assertSame($right, (string)@file_get_contents($file), 'run this test once with WRITE_SCORE_FORM_FIELDS=1 and commit the file');
    }
}
