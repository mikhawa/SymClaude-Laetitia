<?php

declare(strict_types=1);

namespace App\Tests\Functional\Legal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * La page « données personnelles » décrit la préproduction Dokploy (emails capturés, sauvegardes des Volume Backups)
 * seulement quand `MAILER_CAPTURE=1` et `SAUVEGARDES=dokploy` ; sans eux, le texte de la variante VPS est inchangé.
 */
final class PreproductionDokployTest extends WebTestCase
{
    private const VARIABLES = ['MAILER_CAPTURE' => '0', 'SAUVEGARDES' => 'restic'];

    protected function tearDown(): void
    {
        $this->poser(self::VARIABLES);
        parent::tearDown();
    }

    /**
     * @param array<string, string> $valeurs
     */
    private function poser(array $valeurs): void
    {
        foreach ($valeurs as $nom => $valeur) {
            putenv($nom.'='.$valeur);
            $_ENV[$nom] = $_SERVER[$nom] = $valeur;
        }
    }

    private function contenu(string $url, string $capture, string $sauvegardes): string
    {
        self::ensureKernelShutdown();
        $this->poser(['MAILER_CAPTURE' => $capture, 'SAUVEGARDES' => $sauvegardes]);
        $client = static::createClient();
        $client->request('GET', $url, server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        self::assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, string, string}>
     */
    public static function langues(): iterable
    {
        yield 'français' => [
            '', '<strong>un fournisseur d\'envoi d\'emails', 'aucun fournisseur d\'envoi d\'emails', 'un email vous en informe',
            '7 sauvegardes quotidiennes et 4 hebdomadaires', '7 sauvegardes sont conservées', 'supprimé au bout de 7 jours',
        ];
        yield 'anglais' => [
            '/en', '<strong>an email delivery provider', 'no email delivery provider', 'you are told by email',
            '7 daily and 4 weekly backups', '7 backups are kept', 'deleted after 7 days',
        ];
        yield 'japonais' => [
            '/ja', 'メール配信事業者</strong>：', 'メール配信事業者はありません', 'メールでお知らせします',
            '日次7件と週次4件', '7件のバックアップを保管します', '7日後に削除されます',
        ];
    }

    #[Test]
    #[DataProvider('langues')]
    public function leTexteParDefautResteCeluiDeLaVarianteVps(string $prefixe, string $fournisseur, string $aucun, string $emailCommande, string $restic, string $dokploy, string $purge): void
    {
        $contenu = $this->contenu($prefixe.'/donnees-personnelles', '0', 'restic');

        self::assertStringContainsString($fournisseur, $contenu);
        self::assertStringNotContainsString($aucun, $contenu);
        self::assertStringContainsString($emailCommande, $contenu);
        self::assertStringContainsString($restic, $contenu);
        self::assertStringNotContainsString($dokploy, $contenu);
    }

    #[Test]
    #[DataProvider('langues')]
    public function lePreproductionDokployDecritLesEmailsCapturesEtLesSauvegardes(string $prefixe, string $fournisseur, string $aucun, string $emailCommande, string $restic, string $dokploy, string $purge): void
    {
        $contenu = $this->contenu($prefixe.'/donnees-personnelles', '1', 'dokploy');

        self::assertStringContainsString($aucun, $contenu);
        self::assertStringNotContainsString($fournisseur, $contenu);
        self::assertStringNotContainsString($emailCommande, $contenu);
        self::assertStringContainsString('500', $contenu);
        self::assertStringContainsString($purge, $contenu);
        self::assertStringContainsString($dokploy, $contenu);
        self::assertStringNotContainsString($restic, $contenu);
    }

    #[Test]
    public function chaqueFaitSeChoisitIndependamment(): void
    {
        $contenu = $this->contenu('/donnees-personnelles', '1', 'restic');
        self::assertStringContainsString('aucun fournisseur d\'envoi d\'emails', $contenu);
        self::assertStringContainsString('7 sauvegardes quotidiennes et 4 hebdomadaires', $contenu);

        $contenu = $this->contenu('/donnees-personnelles', '0', 'dokploy');
        self::assertStringContainsString('<strong>un fournisseur d\'envoi d\'emails', $contenu);
        self::assertStringContainsString('7 sauvegardes sont conservées', $contenu);
    }
}
