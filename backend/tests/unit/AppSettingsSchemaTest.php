<?php

namespace Tests\Unit;

use Tests\Support\Fase1TestCase;

/**
 * FR-PRY-05: app_settings are versioned by effective_from and unknown keys are
 * rejected (SEC-03).
 *
 * The controller itself needs a full HTTP request, so this test checks the
 * schema rules the endpoint relies on: uniqueness of (key, effective_from) and
 * the PRD "Settings awal" key set.
 *
 * @internal
 */
final class AppSettingsSchemaTest extends Fase1TestCase
{
    public function testAKeyCanHaveSeveralVersionedValues(): void
    {
        $db  = db_connect();
        $now = '2027-01-01 00:00:00';

        foreach (['2027-01-01', '2027-04-01'] as $effectiveFrom) {
            $db->table('app_settings')->insert([
                'key'            => 'hijri_offset',
                'value'          => '0',
                'effective_from' => $effectiveFrom,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        }

        $rows = $db->table('app_settings')->where('key', 'hijri_offset')->get()->getResultArray();

        $this->assertCount(2, $rows);
    }

    public function testTheSameKeyAndEffectiveDateIsRejectedByTheUniqueIndex(): void
    {
        $db  = db_connect();
        $now = '2027-01-01 00:00:00';

        $row = [
            'key'            => 'enable_device_flag',
            'value'          => '1',
            'effective_from' => '2027-01-01',
            'created_at'     => $now,
            'updated_at'     => $now,
        ];

        $db->table('app_settings')->insert($row);

        $this->expectException(\Throwable::class);
        $db->table('app_settings')->insert($row);
    }

    public function testThePrdDefaultSettingsAreTheOnlySupportedKeys(): void
    {
        $reflection = new \ReflectionClass(
            \App\Controllers\Api\V1\Admin\SettingsController::class
        );

        $keys = $reflection->getConstant('ALLOWED_KEYS');
        $defaults = $reflection->getConstant('DEFAULTS');

        // PRD Bab 8 "Settings awal".
        $expected = [
            'hijri_offset',
            'halangan_excludes_tilawah',
            'halangan_excludes_matsurat',
            'enable_device_flag',
            'mushaf_total_pages',
        ];

        sort($keys);
        sort($expected);

        $defaultKeys = array_keys($defaults);
        sort($defaultKeys);

        $this->assertSame($expected, $keys);
        $this->assertSame($expected, $defaultKeys);

        // PO-10: cycle_mode is fixed to end_on_mentoring and is not a setting.
        $this->assertNotContains('cycle_mode', $keys);
    }

    public function testHijriOffsetDefaultIsZero(): void
    {
        $reflection = new \ReflectionClass(
            \App\Controllers\Api\V1\Admin\SettingsController::class
        );

        $defaults = $reflection->getConstant('DEFAULTS');

        $this->assertSame('0', $defaults['hijri_offset']);
        // PO-05: tilawah and Al-Ma'tsurat do not count during halangan.
        $this->assertSame('1', $defaults['halangan_excludes_tilawah']);
        $this->assertSame('1', $defaults['halangan_excludes_matsurat']);
        $this->assertSame('1', $defaults['enable_device_flag']);
    }
}
