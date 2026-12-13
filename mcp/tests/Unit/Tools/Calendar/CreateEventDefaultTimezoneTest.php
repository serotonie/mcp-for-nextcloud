<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Calendar;

use Sabre\VObject\Reader;
use PHPUnit\Framework\Attributes\DataProvider;

final class CreateEventDefaultTimezoneTest extends CalendarTestCase {
	public function testUnsetPreferenceUsesAccountTimezone(): void {
		$item = self::json($this->call('calendar_create_event', [
			'calendar' => self::PERSONAL, 'summary' => 'Test',
			'start' => '2026-11-23T17:00:00Z', 'end' => '2026-11-23T19:00:00Z',
		]));
		$event = Reader::read($this->dav->calls[0][1][2])->VEVENT;
		self::assertSame('America/Sao_Paulo', $item['timeZone']);
		self::assertSame('20261123T140000', $event->DTSTART->getValue());
	}

	public function testConfiguredAndExplicitZonesOverrideAccountTimezone(): void {
		$this->creationTimezone = 'America/New_York';
		$args = ['calendar' => self::PERSONAL, 'summary' => 'Test',
			'start' => '2026-11-23T17:00:00Z', 'end' => '2026-11-23T19:00:00Z'];
		$configured = self::json($this->call('calendar_create_event', $args));
		$explicit = self::json($this->call('calendar_create_event', $args + ['timeZone' => 'Asia/Tokyo']));
		self::assertSame('America/New_York', $configured['timeZone']);
		self::assertSame('Asia/Tokyo', $explicit['timeZone']);
		$this->creationTimezone = 'Not/A_Timezone';
		$explicit = self::json($this->call('calendar_create_event', $args + ['timeZone' => 'Asia/Tokyo']));
		self::assertSame('Asia/Tokyo', $explicit['timeZone']);
	}

	public static function unavailableAccountTimezones(): array {
		return ['missing' => [''], 'invalid' => ['Not/A_Timezone']];
	}

	#[DataProvider('unavailableAccountTimezones')]
	public function testUnavailableAccountTimezoneUsesSystemTimezone(string $accountTimezone): void {
		$this->accountTimezone = $accountTimezone;
		$this->systemTimezone = 'Asia/Tokyo';
		$item = self::json($this->call('calendar_create_event', [
			'calendar' => self::PERSONAL, 'summary' => 'Test',
			'start' => '2026-11-23T17:00:00Z', 'end' => '2026-11-23T19:00:00Z',
		]));
		$event = Reader::read($this->dav->calls[0][1][2])->VEVENT;
		self::assertSame('Asia/Tokyo', $item['timeZone']);
		self::assertSame('20261124T020000', $event->DTSTART->getValue());
	}

	public function testMissingAccountAndSystemTimezonesUsePhpTimezone(): void {
		$this->accountTimezone = '';
		$this->systemTimezone = '';
		$this->call('calendar_create_event', [
			'calendar' => self::PERSONAL, 'summary' => 'Test',
			'start' => '2026-11-23T17:00:00Z', 'end' => '2026-11-23T19:00:00Z',
		]);
		$event = Reader::read($this->dav->calls[0][1][2])->VEVENT;
		self::assertSame(date_default_timezone_get(), $event->DTSTART->getDateTime()->getTimezone()->getName());
		self::assertSame(strtotime('2026-11-23T17:00:00Z'), $event->DTSTART->getDateTime()->getTimestamp());
	}
}
