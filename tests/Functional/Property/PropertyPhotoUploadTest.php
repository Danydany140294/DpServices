<?php

namespace App\Tests\Functional\Property;

use App\Entity\Property;
use App\Tests\Support\AppWebTestCase;

/**
 * Point E24 : envoi des photos de logement (taille, extension, type réel,
 * script déguisé en image, nom généré, emplacement).
 */
final class PropertyPhotoUploadTest extends AppWebTestCase
{
    private string $dir;
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = (string) static::getContainer()->getParameter('app.property_photos_dir');
        $this->tmp = sys_get_temp_dir().'/dp-photo-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
        $this->emptyDir($this->dir);
        $this->login($this->createUser('ROLE_ADMIN'));
    }

    protected function tearDown(): void
    {
        $this->emptyDir($this->dir);
        $this->emptyDir($this->tmp);
        @rmdir($this->tmp);
        parent::tearDown();
    }

    public function testPhotosAreStoredOutsideTestsWithRandomName(): void
    {
        self::assertStringEndsWith('var/test-uploads/properties', str_replace(chr(92), '/', $this->dir));
        $prod = str_replace('when@test', '', (string) file_get_contents(__DIR__.'/../../../config/services.yaml'));
        self::assertStringContainsString("app.property_photos_dir: '%kernel.project_dir%/public/uploads/properties'", $prod);
    }

    public function testValidImageIsStoredUnderGeneratedNameFromRealType(): void
    {
        $this->submit($this->png('Maison de Mme Dupont.png'));
        $property = $this->lastProperty();
        self::assertNotNull($property);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}\.png$/', (string) $property->getPhoto());
        self::assertFileExists($this->dir.'/'.$property->getPhoto());
        self::assertSame([$property->getPhoto()], $this->stored(), 'un seul fichier, aucune trace du nom d\'origine');
    }

    public function testExtensionNotMatchingRealContentIsRejected(): void
    {
        // Vraie image PNG envoyée sous le nom « photo.jpg » : extension et contenu en désaccord.
        $this->submit($this->png('photo.jpg'));
        self::assertNull($this->lastProperty());
        self::assertSame([], $this->stored());
    }

    public function testScriptRenamedAsImageIsRejected(): void
    {
        $path = $this->tmp.'/photo.jpg';
        // Contenu PHP inoffensif (un vrai webshell serait supprimé par l'antivirus).
        file_put_contents($path, "<?php echo 'script déguisé en image';
");
        $this->submit($path);
        self::assertNull($this->lastProperty());
        self::assertSame([], $this->stored());
        self::assertStringContainsString('⚠️', (string) $this->client->getResponse()->getContent(), 'erreur affichée');
    }

    public function testImageWithPhpExtensionIsRejected(): void
    {
        $this->submit($this->png('photo.php'));
        self::assertNull($this->lastProperty());
        self::assertSame([], $this->stored());
    }

    public function testDisallowedRealTypeIsRejected(): void
    {
        $path = $this->tmp.'/anim.png';
        $img = imagecreatetruecolor(2, 2);
        imagegif($img, $path);
        $this->submit($path);
        self::assertNull($this->lastProperty());
        self::assertSame([], $this->stored());
    }

    public function testTooLargeFileIsRejected(): void
    {
        $path = $this->png('grande.png');
        $fh = fopen($path, 'a');
        fwrite($fh, str_repeat("\0", 4 * 1024 * 1024 + 10));
        fclose($fh);
        $this->submit($path);
        self::assertNull($this->lastProperty());
        self::assertSame([], $this->stored());
    }

    public function testReplacingAndDeletingRemovesOldFiles(): void
    {
        $this->submit($this->png('a.png'));
        $property = $this->lastProperty();
        $first = $property->getPhoto();

        $crawler = $this->client->request('GET', '/admin/properties/'.$property->getId().'/edit');
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $form['property[photoFile]']->upload($this->png('b.png'));
        $this->client->submit($form);
        $second = $this->reload($property)->getPhoto();
        self::assertNotSame($first, $second);
        self::assertSame([$second], $this->stored(), 'ancienne photo supprimée');

        $this->client->request('POST', '/admin/properties/'.$property->getId().'/delete', ['_token' => $this->csrf('delete_property'.$property->getId())]);
        self::assertSame([], $this->stored(), 'photo supprimée avec le logement');
    }

    public function testNginxNeverExecutesPhpInUploads(): void
    {
        $conf = (string) file_get_contents(__DIR__.'/../../../docker/prod/nginx.conf');
        $flat = (string) preg_replace('/\s+/', ' ', $conf);
        self::assertStringContainsString('location ^~ /uploads/ { location ~ '.chr(92).'.php$ { return 404; }', $flat);
    }

    private function submit(string $file): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $crawler = $this->client->request('GET', '/admin/properties/new');
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $form['property[name]'] = 'Villa test';
        $form['property[city]'] = 'Nîmes';
        $form['property[color]']->select('#7986cb');
        $form['property[owner]']->select((string) $owner->getId());
        $form['property[photoFile]']->upload($file);
        $this->client->submit($form);
    }

    private function png(string $name): string
    {
        $path = $this->tmp.'/'.$name;
        $img = imagecreatetruecolor(4, 4);
        imagepng($img, $path);

        return $path;
    }

    private function lastProperty(): ?Property
    {
        $this->em->clear();

        return $this->em->getRepository(Property::class)->findOneBy(['name' => 'Villa test'], ['id' => 'DESC']);
    }

    /** @return list<string> */
    private function stored(): array
    {
        return is_dir($this->dir) ? array_values(array_diff(scandir($this->dir), ['.', '..'])) : [];
    }

    private function emptyDir(string $dir): void
    {
        foreach (is_dir($dir) ? array_diff(scandir($dir), ['.', '..']) : [] as $f) {
            @unlink($dir.'/'.$f);
        }
    }
}
