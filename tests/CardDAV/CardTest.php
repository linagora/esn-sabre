<?php

namespace ESN\CardDAV;

use PHPUnit\Framework\Attributes\DataProvider;

class CardTest extends \PHPUnit\Framework\TestCase {
    private $backend;
    private $bookInfo;
    private $cardData;

    protected function setUp(): void {
        $this->backend = $this->createMock(\Sabre\CardDAV\Backend\BackendInterface::class);
        $this->bookInfo = [
            'id' => 'book',
            'principaluri' => 'principals/team-addressbooks/team',
        ];
        $this->cardData = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Carol\r\nEND:VCARD\r\n";
    }

    #[DataProvider('explicitACLs')]
    function testLazyLoadingPreservesTheExplicitACL(array $acl) {
        $this->backend->expects($this->once())
            ->method('getCard')
            ->with('book', 'carol.vcf')
            ->willReturn(['uri' => 'carol.vcf', 'carddata' => $this->cardData]);
        $card = new Card($this->backend, $this->bookInfo, [
            'uri' => 'carol.vcf',
            'acl' => $acl,
        ]);

        $actualCardData = $card->get();

        $this->assertSame($this->cardData, $actualCardData);
        $this->assertSame($acl, $card->getACL());
    }

    public static function explicitACLs(): array {
        return [
            'delegated reader' => [
                'acl' => [
                    ['privilege' => '{DAV:}read', 'principal' => 'principals/users/alice'],
                ],
            ],
            'public reader' => [
                'acl' => [
                    ['privilege' => '{DAV:}read', 'principal' => '{DAV:}authenticated'],
                ],
            ],
            'read-only owner' => [
                'acl' => [
                    ['privilege' => '{DAV:}read', 'principal' => 'principals/team-addressbooks/team'],
                ],
            ],
            'empty ACL' => ['acl' => []],
        ];
    }

    function testRepeatedReadsKeepTheACLWithoutFetchingTheCardAgain() {
        $acl = [['privilege' => '{DAV:}read', 'principal' => 'principals/users/alice']];
        $this->backend->expects($this->once())
            ->method('getCard')
            ->with('book', 'carol.vcf')
            ->willReturn(['uri' => 'carol.vcf', 'carddata' => $this->cardData]);
        $card = new Card($this->backend, $this->bookInfo, [
            'uri' => 'carol.vcf',
            'acl' => $acl,
        ]);

        $card->get();
        $actualCardData = $card->get();

        $this->assertSame($this->cardData, $actualCardData);
        $this->assertSame($acl, $card->getACL());
    }

    function testPreloadedCardKeepsTheACLWithoutFetchingTheBackend() {
        $acl = [['privilege' => '{DAV:}read', 'principal' => 'principals/users/alice']];
        $this->backend->expects($this->never())->method('getCard');
        $card = new Card($this->backend, $this->bookInfo, [
            'uri' => 'carol.vcf',
            'carddata' => $this->cardData,
            'acl' => $acl,
        ]);

        $actualCardData = $card->get();

        $this->assertSame($this->cardData, $actualCardData);
        $this->assertSame($acl, $card->getACL());
    }

    function testCardWithoutExplicitACLRetainsTheOwnerFallback() {
        $this->backend->expects($this->once())
            ->method('getCard')
            ->with('book', 'carol.vcf')
            ->willReturn(['uri' => 'carol.vcf', 'carddata' => $this->cardData]);
        $card = new Card($this->backend, $this->bookInfo, ['uri' => 'carol.vcf']);

        $card->get();

        $this->assertSame([
            [
                'privilege' => '{DAV:}all',
                'principal' => 'principals/team-addressbooks/team',
                'protected' => true,
            ],
        ], $card->getACL());
    }
}
