<?php

namespace App\Tests\Functional\Property;

use App\Tests\Support\AppWebTestCase;

/** Session 3, point 23 : chaque pastille de couleur est groupée avec son nom ; l'icône de la prochaine mission prend la couleur du site. */
final class PropertyColorPickerTest extends AppWebTestCase
{
    public function testEachSwatchIsWrappedWithItsLabel(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/properties/new');
        $choices = $crawler->filter('#property_color > .color-choice');
        self::assertGreaterThanOrEqual(11, $choices->count());
        foreach ($choices as $choice) {
            $input = $choice->getElementsByTagName('input')->item(0);
            $label = $choice->getElementsByTagName('label')->item(0);
            self::assertNotNull($input);
            self::assertNotNull($label);
            self::assertSame($input->getAttribute('id'), $label->getAttribute('for'));
        }
    }

    public function testNoPurpleIconColourLeft(): void
    {
        $css = (string) file_get_contents(__DIR__.'/../../../public/css/app.css');
        foreach (['.next-mission-card i{', '.mobile-notif-btn i{'] as $sel) {
            $rule = substr($css, (int) strpos($css, $sel), 120);
            self::assertStringContainsString('var(--gold)', $rule, $sel);
            self::assertStringNotContainsStringIgnoringCase('#4F46E5', $rule, $sel);
        }
    }
}
