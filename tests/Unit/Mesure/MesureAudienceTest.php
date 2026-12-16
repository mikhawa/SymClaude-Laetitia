<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mesure;

use App\Mesure\MesureAudience;
use App\Mesure\PolitiqueMesureSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(MesureAudience::class)]
#[CoversClass(PolitiqueMesureSubscriber::class)]
final class MesureAudienceTest extends TestCase
{
    /**
     * Le signalement « une fois par processus » est mémorisé dans une propriété statique :
     * d'autres tests du même processus (tests fonctionnels) peuvent déjà avoir signalé la
     * même configuration. On repart d'un état vierge pour que l'ordre des tests n'importe pas.
     */
    protected function setUp(): void
    {
        new \ReflectionProperty(MesureAudience::class, 'dejaSignalees')->setValue(null, []);
    }

    #[Test]
    public function sansConfigurationLeSuiviEstInactifEtSilencieux(): void
    {
        $journal = $this->createMock(LoggerInterface::class);
        $journal->expects(self::never())->method('error');

        $mesure = new MesureAudience('', '', $journal);

        self::assertFalse($mesure->estActive());
        self::assertSame('', $mesure->origine());
    }

    #[Test]
    public function uneConfigurationValideActiveLeSuivi(): void
    {
        $mesure = new MesureAudience('https://matomo.cf2m.tech/', '4', $this->createStub(LoggerInterface::class));

        self::assertTrue($mesure->estActive());
        self::assertSame('https://matomo.cf2m.tech/', $mesure->url());
        self::assertSame(4, $mesure->identifiantSite());
        self::assertSame('https://matomo.cf2m.tech', $mesure->origine());
    }

    #[Test]
    public function lOrigineConserveLePortEtLaisseLeChemin(): void
    {
        $mesure = new MesureAudience('https://stats.exemple.be:8443/matomo/', '12', $this->createStub(LoggerInterface::class));

        self::assertSame('https://stats.exemple.be:8443', $mesure->origine());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalides(): iterable
    {
        yield 'relative au protocole' => ['//matomo.cf2m.tech/', '4'];
        yield 'http clair' => ['http://matomo.cf2m.tech/', '4'];
        yield 'sans barre finale' => ['https://matomo.cf2m.tech', '4'];
        yield 'identifiants dans l\'URL' => ['https://a:b@matomo.cf2m.tech/', '4'];
        yield 'paramètres' => ['https://matomo.cf2m.tech/?x=1', '4'];
        yield 'espace dans l\'hôte' => ['https://matomo .cf2m.tech/', '4'];
        yield 'valeur de désactivation' => ['desactive', '4'];
        yield 'identifiant vide' => ['https://matomo.cf2m.tech/', ''];
        yield 'identifiant non entier' => ['https://matomo.cf2m.tech/', '4a'];
        yield 'identifiant nul' => ['https://matomo.cf2m.tech/', '0'];
        yield 'identifiant négatif' => ['https://matomo.cf2m.tech/', '-4'];
        yield 'identifiant seul' => ['', '4'];
        yield 'port hors limite' => ['https://matomo.cf2m.tech:99999/', '4'];
        yield 'port nul' => ['https://matomo.cf2m.tech:0/', '4'];
        yield 'port 65536' => ['https://matomo.cf2m.tech:65536/', '4'];
    }

    #[Test]
    #[DataProvider('invalides')]
    public function uneValeurInvalideDesactiveLeSuiviEtJournaliseUnAvertissement(string $url, string $identifiant): void
    {
        $journal = $this->createMock(LoggerInterface::class);
        $journal->expects(self::once())->method('error');

        $mesure = new MesureAudience($url, $identifiant, $journal);

        self::assertFalse($mesure->estActive());
        self::assertSame('', $mesure->url());
    }

    #[Test]
    public function lePort65535EstAccepte(): void
    {
        $mesure = new MesureAudience('https://matomo.cf2m.tech:65535/', '4', $this->createStub(LoggerInterface::class));

        self::assertTrue($mesure->estActive());
        self::assertSame('https://matomo.cf2m.tech:65535', $mesure->origine());
    }

    #[Test]
    public function lAvertissementEstJournaliseUneSeuleFoisParConfigurationEtParProcessus(): void
    {
        $journal = $this->createMock(LoggerInterface::class);
        $journal->expects(self::once())->method('error');

        new MesureAudience('https://une-valeur-unique.example', '7', $journal);
        new MesureAudience('https://une-valeur-unique.example', '7', $journal);
    }

    #[Test]
    public function lesDeuxEnTetesDeLaPolitiqueSontReecritsEtLeModeRapportAussi(): void
    {
        $sujet = new PolitiqueMesureSubscriber(new MesureAudience('https://matomo.cf2m.tech/', '4', $this->createStub(LoggerInterface::class)));
        $reponse = new Response();
        $reponse->headers->set('Content-Security-Policy', ["default-src 'none'; script-src 'self'; connect-src 'self'; img-src 'self'", "script-src 'self' 'nonce-a'; img-src data:"]);
        $reponse->headers->set('Content-Security-Policy-Report-Only', ["script-src 'self'; connect-src 'self'"]);

        $sujet->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $reponse));

        $enforce = $reponse->headers->all('content-security-policy');
        self::assertCount(2, $enforce);
        self::assertSame("default-src 'none'; script-src 'self' https://matomo.cf2m.tech; connect-src 'self' https://matomo.cf2m.tech; img-src 'self' https://matomo.cf2m.tech", $enforce[0]);
        self::assertSame("script-src 'self' 'nonce-a' https://matomo.cf2m.tech; img-src data: https://matomo.cf2m.tech", $enforce[1]);
        $rapport = $reponse->headers->all('content-security-policy-report-only');
        self::assertSame(["script-src 'self' https://matomo.cf2m.tech; connect-src 'self' https://matomo.cf2m.tech"], $rapport);
    }

    #[Test]
    public function sansSuiviActifLesEnTetesNeSontPasTouches(): void
    {
        $sujet = new PolitiqueMesureSubscriber(new MesureAudience('', '', $this->createStub(LoggerInterface::class)));
        $reponse = new Response();
        $reponse->headers->set('Content-Security-Policy', "script-src 'self'");

        $sujet->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $reponse));

        self::assertSame(["script-src 'self'"], $reponse->headers->all('content-security-policy'));
    }

    #[Test]
    public function laPolitiqueEstCompleteeSurTroisDirectivesSeulement(): void
    {
        $politique = "default-src 'none'; script-src 'self' 'nonce-abc'; style-src 'self' 'nonce-abc'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self'; report-uri /csp-rapport";

        $resultat = PolitiqueMesureSubscriber::completer($politique, 'https://matomo.cf2m.tech');

        self::assertStringContainsString("script-src 'self' 'nonce-abc' https://matomo.cf2m.tech;", $resultat);
        self::assertStringContainsString("img-src 'self' data: https://matomo.cf2m.tech;", $resultat);
        self::assertStringContainsString("connect-src 'self' https://matomo.cf2m.tech;", $resultat);
        self::assertSame(3, substr_count($resultat, 'matomo.cf2m.tech'));
        self::assertStringNotContainsString('*', $resultat);
        self::assertSame($politique, str_replace(' https://matomo.cf2m.tech', '', $resultat));
    }

    #[Test]
    public function laPolitiqueNEstPasModifieeDeuxFois(): void
    {
        $une = PolitiqueMesureSubscriber::completer("script-src 'self'; connect-src 'self'; img-src 'self'", 'https://m.example');

        self::assertSame($une, PolitiqueMesureSubscriber::completer($une, 'https://m.example'));
    }
}
