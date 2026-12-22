<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\Mime\Email;

final class OutputEscapingTest extends AppWebTestCase
{
    private const PAYLOAD = "O'Brien');alert(1);//";

    public function testUserNamesAreJsEscapedInConfirmDialogs(): void
    {
        $this->createUser('ROLE_OWNER', ['firstname' => self::PAYLOAD]);
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
        // Valeur de l'attribut telle que le navigateur la décode avant d'exécuter le JS.
        $onsubmit = (string) $crawler->filter('form[action$="/delete"]')->first()->attr('onsubmit');
        self::assertStringNotContainsString("O'Brien", $onsubmit);
        self::assertStringContainsString('O\u0027Brien', $onsubmit);
    }

    public function testLeadEmailIsJsEscapedInDevisPreview(): void
    {
        $lead = $this->createLead(['email' => "x');alert(1);//@example.test"]);
        $devis = $this->createDevis($lead);
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/devis/apercu/'.$devis->getId());
        self::assertResponseIsSuccessful();
        $onsubmit = (string) $crawler->filter('form[action*="/envoyer/"]')->attr('onsubmit');
        self::assertStringNotContainsString("x');alert(1)", $onsubmit);
        self::assertStringContainsString('x\u0027', $onsubmit);
    }

    public function testTransactionalEmailEscapesUserData(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER', ['firstname' => '<img src=x onerror=alert(1)>']);
        $property = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => '<script>alert(2)</script>']);
        $mission = $this->createMission($property, $agent, CleaningRequest::STATUS_PENDING);

        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/requests/'.$mission->getId().'/validate');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form:not(.logout-form)')->form());
        self::assertResponseRedirects();

        self::assertEmailCount(1);
        /** @var Email $email */
        $email = self::getMailerMessage();
        $html = (string) $email->getHtmlBody();
        self::assertStringNotContainsString('<script>alert(2)</script>', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }
}
