<?php

namespace App\Tests\Functional\Interface;

use App\Service\Site\AmbiancePhotos;
use App\Service\Site\SitePhotoLibrary;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Lot 2 : photos du site choisies dans Paramètres (connexion, états vides, erreurs). */
final class SitePhotosTest extends AppWebTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = (string) static::getContainer()->getParameter('app.site_photos_dir');
        self::assertStringContainsString('test-uploads', $this->dir, 'jamais le vrai dossier pendant les tests');
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
    }

    /** JPEG paysage 400×200 avec un bloc EXIF (orientation 6 = à tourner, et un faux marqueur GPS). */
    public static function jpegWithExif(): string
    {
        $img = imagecreatetruecolor(400, 200);
        imagefill($img, 0, 0, imagecolorallocate($img, 20, 90, 70));
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = (string) ob_get_clean();
        // TIFF petit-boutiste : 1 entrée IFD (0x0112 Orientation = 6), puis un texte repère.
        $tiff = 'II'.pack('v', 42).pack('V', 8).pack('v', 1).pack('vvVv', 0x0112, 3, 1, 6).pack('v', 0).pack('V', 0).'GPS-REPERE-SECRET';
        $app1 = "Exif\0\0".$tiff;

        return "\xFF\xD8\xFF\xE1".pack('n', \strlen($app1) + 2).$app1.substr($jpeg, 2);
    }

    private function upload(string $bytes, bool|array $accord = true, string $name = 'photo.jpg'): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'dp');
        file_put_contents($tmp, $bytes);
        $this->client->request('POST', '/admin/parametres/photos', ['_token' => $this->csrf('site_photo_add')] + (\is_array($accord) ? $accord + ['accord' => '1'] : ($accord ? ['accord' => '1'] : [])), ['photo' => new UploadedFile($tmp, $name, null, null, true)]);
    }

    public function testOrientationIsReadFromExif(): void
    {
        self::assertSame(6, SitePhotoLibrary::orientationJpeg(self::jpegWithExif()));
        self::assertSame(1, SitePhotoLibrary::orientationJpeg('pas une image'));
    }

    public function testAdminAddsAPhotoThatIsLightenedStraightenedAndStripped(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->upload(self::jpegWithExif());
        self::assertResponseRedirects('/admin/parametres#photos-du-site');

        $photos = static::getContainer()->get(SitePhotoLibrary::class)->all();
        self::assertCount(1, $photos);
        foreach (['grande', 'moyenne'] as $t) {
            $file = $this->dir.'/'.$photos[0]['nom'].'-'.$t.'.jpg';
            $bytes = (string) file_get_contents($file);
            self::assertStringNotContainsString('Exif', $bytes, 'métadonnées retirées');
            self::assertStringNotContainsString('GPS-REPERE-SECRET', $bytes);
            [$w, $h] = getimagesize($file);
            self::assertLessThan($h, $w, 'photo redressée (orientation 6)');
        }
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $photos[0]['nom'], 'nom aléatoire, sans le nom d\'origine');

        $crawler = $this->client->request('GET', '/admin/parametres');
        self::assertStringContainsString('accord du propriétaire', $crawler->filter('#photos-du-site')->text());
    }

    public function testConsentIsRequiredAndOnlyImagesAreAccepted(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->upload(self::jpegWithExif(), false);
        self::assertCount(0, static::getContainer()->get(SitePhotoLibrary::class)->all());
        $this->upload('<?php echo 1;', true, 'photo.jpg');
        self::assertCount(0, static::getContainer()->get(SitePhotoLibrary::class)->all());
    }

    public function testSixPhotosAtMostAndRemoval(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        for ($i = 0; $i < 7; ++$i) {
            $this->upload(self::jpegWithExif());
        }
        $lib = static::getContainer()->get(SitePhotoLibrary::class);
        self::assertCount(6, $lib->all());
        $nom = $lib->all()[0]['nom'];

        $this->client->request('POST', '/admin/parametres/photos/'.$nom.'/retirer', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/parametres/photos/'.$nom.'/retirer', ['_token' => $this->csrf('site_photo_remove'.$nom)]);
        self::assertCount(5, $lib->all());
    }

    public function testOnlyAdminManagesPhotos(): void
    {
        foreach (['ROLE_OWNER', 'ROLE_CLEANER'] as $role) {
            $this->login($this->createUser($role));
            $this->client->request('POST', '/admin/parametres/photos', ['_token' => 'x']);
            self::assertResponseStatusCodeSame(403);
            $this->logout();
        }
    }

    public function testLoginShowsCarouselWithOnePhotoLoadedFirst(): void
    {
        // Sans photo de l'administrateur : les photos d'ambiance libres, en plein écran derrière la carte.
        $crawler = $this->client->request('GET', '/login');
        self::assertSelectorExists('.cx1 .cx-fond [data-carrousel]');
        self::assertCount(1, $crawler->filter('[data-carrousel] img[src]'), 'une seule photo chargée au départ');
        self::assertCount(4, $crawler->filter('[data-carrousel] img[data-src]'));
        self::assertStringContainsString('/images/ambiance/', (string) $crawler->filter('[data-carrousel] img[src]')->attr('srcset'));
        self::assertStringContainsString('object-position', (string) $crawler->filter('[data-carrousel] img[src]')->attr('style'));
        self::assertSelectorTextNotContains('[data-carrousel]', 'logement');
        // Photos décoratives, sans commande sur la page de connexion (elles s'arrêtent quand on remplit le formulaire).
        self::assertSame('true', $crawler->filter('[data-carrousel]')->attr('aria-hidden'));
        self::assertSelectorNotExists('[data-carrousel-commandes]');
        self::assertSelectorNotExists('.cx [data-carrousel-pause]');

        $this->login($this->createUser('ROLE_ADMIN'));
        $this->upload(self::jpegWithExif());
        $this->upload(self::jpegWithExif());
        $this->logout();

        $crawler = $this->client->request('GET', '/login');
        self::assertSelectorExists('.cx1 [data-carrousel]');
        self::assertCount(1, $crawler->filter('[data-carrousel] img[src]'), 'une seule photo chargée au départ');
        self::assertCount(1, $crawler->filter('[data-carrousel] img[data-src]'));
        // Aucune commande sur la page de connexion, même avec plusieurs photos.
        self::assertCount(0, $crawler->filter('[data-carrousel-pause], [data-carrousel-prec], [data-carrousel-suiv]'));
        self::assertStringNotContainsString('/uploads/properties/', (string) $this->client->getResponse()->getContent(), 'jamais les photos des logements');
        self::assertStringNotContainsString('/images/ambiance/', (string) $this->client->getResponse()->getContent(), 'les photos de l\'administrateur remplacent les photos d\'ambiance');
    }

    public function testFocalPointIsStoredAndUsed(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->upload(self::jpegWithExif(), ['point' => 'droite']);
        $this->upload(self::jpegWithExif(), ['point' => 'pas-un-point']);
        $photos = static::getContainer()->get(SitePhotoLibrary::class)->all();
        self::assertEqualsCanonicalizing(['droite', 'centre'], array_column($photos, 'point'), 'un point inconnu devient « centre »');
        self::assertContains('72% 50%', array_column($photos, 'position'));
    }

    public function testAmbiancePhotosAreLightCreditedAndWithoutMetadata(): void
    {
        $racine = (string) static::getContainer()->getParameter('kernel.project_dir').'/public';
        $credits = (string) file_get_contents($racine.'/images/ambiance/CREDITS.md');
        // Lot 2 : seule la série « sud » est gardée (les séries « linge » et « hotel » ont été retirées).
        self::assertDirectoryDoesNotExist($racine.'/images/ambiance/linge');
        self::assertDirectoryDoesNotExist($racine.'/images/ambiance/hotel');
        self::assertStringNotContainsString('| linge/', $credits);
        self::assertStringNotContainsString('| hotel/', $credits);
        foreach (['sud'] as $serie) {
            $photos = (new AmbiancePhotos())->serie();
            self::assertCount(5, $photos, $serie);
            foreach ($photos as $p) {
                self::assertStringContainsString('| '.$serie.'/'.$p['nom'].' |', $credits, 'chaque photo est créditée');
                foreach ([480, 960, 1600, 2560] as $l) {
                    $fichier = $racine.'/images/ambiance/'.$serie.'/'.$p['nom'].'-'.$l.'.jpg';
                    self::assertFileExists($fichier);
                    $octets = (string) file_get_contents($fichier);
                    self::assertLessThan(2560 === $l ? 700_000 : 300_000, \strlen($octets), 'photo allégée : '.$fichier);
                    self::assertStringNotContainsString('Exif', substr($octets, 0, 4096), 'sans EXIF : '.$fichier);
                    self::assertStringNotContainsString('��', substr($octets, 0, 64), 'sans commentaire : '.$fichier);
                    self::assertStringNotContainsString('http://ns.adobe.com/xap', substr($octets, 0, 8192), 'sans XMP : '.$fichier);
                }
            }
        }
        self::assertStringContainsString('Licence Unsplash', $credits);
    }
}
