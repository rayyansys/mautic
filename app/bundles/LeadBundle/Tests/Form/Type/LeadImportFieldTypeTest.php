<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Form\Type;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Form\Type\LeadImportFieldType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class LeadImportFieldTypeTest extends TestCase
{
    /**
     * @var array<string, array<string, string>>
     */
    private const ALL_FIELDS = [
        'mautic.lead.contact' => [
            'id'                  => 'mautic.lead.import.label.id',
            'created_at'          => 'Created At',
            'rayyan_id'           => 'Rayyan ID',
            'subscription_status' => 'Subscription Status',
            'firstname'           => 'First Name',
            'lastname'            => 'Last Name',
            'email'               => 'Email',
            'phone'               => 'Phone',
            'city'                => 'City',
            'website'             => 'Website',
        ],
        'mautic.lead.company' => [
            'companyphone'       => 'Phone',
            'companydescription' => 'Description',
            'companywebsite'     => 'Website',
        ],
        'mautic.lead.special_fields' => [
            'tags' => 'mautic.lead.import.label.tags',
        ],
    ];

    private LeadImportFieldType $type;

    protected function setUp(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id): string => ['mautic.lead.import.label.id' => 'ID', 'mautic.lead.import.label.tags' => 'Tags'][$id] ?? $id
        );

        $this->type = new LeadImportFieldType($translator, $this->createMock(EntityManagerInterface::class));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function headerProvider(): iterable
    {
        yield 'alias, as before'            => ['email', 'email'];
        yield 'alias of another group'      => ['companydescription', 'companydescription'];
        yield 'label'                       => ['First Name', 'firstname'];
        yield 'label in another case'       => ['Rayyan Id', 'rayyan_id'];
        yield 'label with underscores'      => ['created_at', 'created_at'];
        yield 'alias with separators'       => ['First_Name', 'firstname'];
        yield 'translated label'            => ['ID', 'id'];
        yield 'own field before company'    => ['Phone', 'phone'];
        yield 'only on a company'           => ['Description', null];
        yield 'special field label'         => ['Tags', null];
        yield 'no such field'               => ['Mailing Street', null];
        yield 'no letters or digits'        => ['---', null];
    }

    #[DataProvider('headerProvider')]
    public function testMatchesHeaderToField(string $header, ?string $expected): void
    {
        $this->assertSame($expected, $this->type->getDefaultValue('column', ['column' => $header], self::ALL_FIELDS));
    }

    public function testKeepsTheHeaderWithoutAFieldList(): void
    {
        $this->assertSame('Anything', $this->type->getDefaultValue('column', ['column' => 'Anything']));
    }

    public function testUnknownColumnHasNoDefault(): void
    {
        $this->assertNull($this->type->getDefaultValue('missing', [], self::ALL_FIELDS));
    }
}
