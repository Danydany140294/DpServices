<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\TestCase;

/** Point A12 : calendrier en français, semaine du lundi, blocs lisibles en vue mois. */
final class CalendarSettingsTest extends TestCase
{
    public function testCalendarIsFrenchStartsMondayAndOnlyAdminCanDrag(): void
    {
        $js = file_get_contents(__DIR__.'/../../assets/calendar.js');
        self::assertStringContainsString("import frLocale from '@fullcalendar/core/locales/fr'", $js);
        self::assertStringContainsString('locale: frLocale', $js);
        self::assertStringContainsString('firstDay: 1', $js);
        self::assertStringContainsString("today: \"Aujourd'hui\"", $js);
        self::assertStringContainsString('editable: Boolean(calendarEl.dataset.csrfMove)', $js);
        $css = file_get_contents(__DIR__.'/../../public/css/app.css');
        self::assertStringContainsString('#calendar .fc-daygrid .fc-mission-event { margin-left: 2px', $css);
    }
}
