<?php

declare(strict_types=1);

namespace App\Tests\Functional\Mesure;

use App\Mesure\ContenuMesureAdmin;
use App\Tests\Functional\Admin\AideAdministration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Mesure d'audience Matomo avec bandeau de consentement : inactive par défaut (`.env`), active quand MATOMO_URL et
 * MATOMO_SITE_ID sont renseignés (préproduction Dokploy). Site public (trois langues) et back-office.
 */
#[CoversClass(ContenuMesureAdmin::class)]
final class MesureAudienceTest extends WebTestCase
{
    use AideAdministration;
    use Factories;
    use ResetDatabase;

    private const ORIGINE = 'https://matomo.cf2m.tech';

    protected function tearDown(): void
    {
        $this->poser('', '');
        parent::tearDown();
    }

    private function poser(string $url, string $identifiant): void
    {
        foreach (['MATOMO_URL' => $url, 'MATOMO_SITE_ID' => $identifiant] as $nom => $valeur) {
            putenv($nom.'='.$valeur);
            $_ENV[$nom] = $_SERVER[$nom] = $valeur;
        }
    }

    private function client(bool $actif): KernelBrowser
    {
        self::ensureKernelShutdown();
        $this->poser($actif ? self::ORIGINE.'/' : '', $actif ? '4' : '');

        return static::createClient();
    }

    private function politique(KernelBrowser $client): string
    {
        return (string) $client->getResponse()->headers->get('Content-Security-Policy');
    }

    private function directive(string $politique, string $nom): string
    {
        foreach (explode(';', $politique) as $directive) {
            if (str_starts_with(trim($directive), $nom.' ')) {
                return trim($directive);
            }
        }
        self::fail('Directive absente : '.$nom);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pagesPubliques(): iterable
    {
        yield 'français' => ['/', 'fr'];
        yield 'anglais' => ['/en/', 'en'];
        yield 'japonais' => ['/ja/', 'ja'];
    }

    #[Test]
    #[DataProvider('pagesPubliques')]
    public function sansConfigurationLaPagePubliqueNePorteNiBandeauNiConfigurationNiOrigine(string $url, string $langue): void
    {
        $client = $this->client(false);
        $client->request('GET', $url, server: ['HTTP_ACCEPT_LANGUAGE' => $langue]);

        self::assertResponseIsSuccessful();
        $contenu = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('mesure-bandeau', $contenu);
        self::assertStringNotContainsString('mesure-audience', $contenu);
        self::assertStringNotContainsString('data-mesure-gerer', $contenu);
        self::assertStringNotContainsString('matomo', strtolower($this->politique($client)));
    }

    #[Test]
    public function uneValeurInvalideLaisseLaPolitiqueInchangee(): void
    {
        $client = $this->client(false);
        $client->request('GET', '/', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $inactive = $this->politique($client);

        self::ensureKernelShutdown();
        $this->poser('desactive', '4');
        $client = static::createClient();
        $client->request('GET', '/', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $invalide = $this->politique($client);

        $sansNonce = static fn (string $p): string => (string) preg_replace('/nonce-[A-Za-z0-9+\/=_-]+/', 'nonce-X', $p);
        self::assertSame($sansNonce($inactive), $sansNonce($invalide));
        self::assertStringNotContainsString('http', $this->directive($inactive, 'script-src'));
        self::assertStringNotContainsString('http', $this->directive($inactive, 'connect-src'));
    }

    #[Test]
    public function sansConfigurationLeBackOfficeNePorteNiBandeauNiOrigine(): void
    {
        $client = $this->client(false);
        $this->connecterAdministrateur($client);
        $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        $contenu = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('mesure-bandeau', $contenu);
        self::assertStringNotContainsString('mesure-audience', $contenu);
        self::assertStringNotContainsString('mesure-gerer', $contenu);
        self::assertStringNotContainsString('matomo', strtolower($this->politique($client)));
    }

    #[Test]
    #[DataProvider('pagesPubliques')]
    public function avecConfigurationLaPagePubliquePorteLeBandeauLaConfigurationEtLaCsp(string $url, string $langue): void
    {
        $client = $this->client(true);
        $crawler = $client->request('GET', $url, server: ['HTTP_ACCEPT_LANGUAGE' => $langue]);

        self::assertResponseIsSuccessful();
        $meta = $crawler->filter('meta[name="mesure-audience"]');
        self::assertCount(1, $meta);
        self::assertSame(self::ORIGINE.'/', $meta->attr('content'));
        self::assertSame('4', $meta->attr('data-site-id'));

        $bandeau = $crawler->filter('#mesure-bandeau');
        self::assertCount(1, $bandeau);
        self::assertSame('region', $bandeau->attr('role'));
        self::assertNotNull($bandeau->attr('hidden'));
        self::assertNotNull($bandeau->attr('data-turbo-permanent'));
        self::assertCount(1, $crawler->filter('#mesure-bandeau [data-mesure-choix="accepte"]'));
        self::assertCount(1, $crawler->filter('#mesure-bandeau [data-mesure-choix="refuse"]'));
        self::assertCount(1, $crawler->filter('#mesure-bandeau a[href*="donnees-personnelles"]'));
        self::assertCount(1, $crawler->filter('footer [data-mesure-gerer]'));

        $contenu = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString(self::ORIGINE, str_replace('content="'.self::ORIGINE.'/"', '', $contenu), 'Origine de Matomo seulement dans la balise meta.');
        self::assertStringNotContainsString('_paq', $contenu);

        $libelles = ['fr' => ['Accepter', 'Refuser', 'Gérer les cookies'], 'en' => ['Accept', 'Decline', 'Manage cookies'], 'ja' => ['同意する', '同意しない', 'Cookieの設定']];
        foreach ($libelles[$langue] as $libelle) {
            self::assertStringContainsString($libelle, $contenu);
        }

        $this->verifierPolitique($this->politique($client));
    }

    #[Test]
    public function avecConfigurationLeBackOfficePorteLeBandeauLeModuleEtLaCsp(): void
    {
        $client = $this->client(true);
        $this->connecterAdministrateur($client);
        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('meta[name="mesure-audience"]'));
        self::assertCount(1, $crawler->filter('#mesure-bandeau'));
        self::assertCount(1, $crawler->filter('.mesure-gerer'), 'Entrée de menu pour retirer le consentement.');
        $contenu = (string) $client->getResponse()->getContent();
        self::assertMatchesRegularExpression('#import\s+[\'"]mesure[\'"]#', $contenu);
        self::assertStringContainsString('styles/mesure', $contenu);

        $politique = $this->politique($client);
        $this->verifierPolitique($politique);
        self::assertStringContainsString("'nonce-", $this->directive($politique, 'script-src'));
    }

    private function verifierPolitique(string $politique): void
    {
        foreach (['script-src', 'connect-src', 'img-src'] as $nom) {
            self::assertStringContainsString(' '.self::ORIGINE, $this->directive($politique, $nom), $nom);
        }
        self::assertSame(3, substr_count($politique, 'matomo.cf2m.tech'));
        self::assertStringNotContainsString('*', $politique);
        self::assertStringNotContainsString('unsafe-', $politique);
        self::assertStringContainsString("default-src 'none'", $politique);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function pagesLegales(): iterable
    {
        yield 'français' => ['/donnees-personnelles', 'fr', 'Mesure d\'audience</h2>'];
        yield 'anglais' => ['/en/donnees-personnelles', 'en', 'Audience measurement</h2>'];
        yield 'japonais' => ['/ja/donnees-personnelles', 'ja', 'アクセス解析</h2>'];
    }

    #[Test]
    #[DataProvider('pagesLegales')]
    public function laPageDonneesPersonnellesDecritLaMesureSeulementQuandElleEstActive(string $url, string $langue, string $titre): void
    {
        $client = $this->client(true);
        $client->request('GET', $url, server: ['HTTP_ACCEPT_LANGUAGE' => $langue]);
        $actif = (string) $client->getResponse()->getContent();

        foreach ([$titre, 'matomo.cf2m.tech', '_pk_id', '_pk_ses', '_pk_ref', 'consentement_mesure', 'CF2M', 'mailto:'] as $attendu) {
            self::assertStringContainsString($attendu, $actif, $attendu);
        }
        self::assertMatchesRegularExpression('/6\s*(mois|months|か月)/u', $actif);
        self::assertDoesNotMatchRegularExpression('/13\s*(mois|months|か月)/u', $actif);
        self::assertDoesNotMatchRegularExpression('/(deux cookies|two cookies|2つのCookie|aucun accès|no access)/u', $actif);
        self::assertMatchesRegularExpression('/30\s*(minutes|分)/u', $actif);
        self::assertStringNotContainsString('aucune bannière de consentement n\'est donc nécessaire', $actif);
        self::assertStringNotContainsString('no consent banner is therefore required', $actif);
        self::assertStringNotContainsString('同意バナーは必要ありません', $actif);

        $client = $this->client(false);
        $client->request('GET', $url, server: ['HTTP_ACCEPT_LANGUAGE' => $langue]);
        $inactif = (string) $client->getResponse()->getContent();
        foreach ([$titre, 'matomo.cf2m.tech', '_pk_id', '_pk_ses', '_pk_ref', 'consentement_mesure'] as $absent) {
            self::assertStringNotContainsString($absent, $inactif, $absent);
        }
        self::assertMatchesRegularExpression('/aucune bannière de consentement|no consent banner|同意バナーは必要ありません/u', $inactif);
    }
}
