<?php

namespace ESN\DAV;

use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;

class ServerTest extends \PHPUnit\Framework\TestCase {

    static function hrefs(): array {
        return [
            'absolute path' => ['/calendars/home/cal/', 'calendars/home/cal'],
            'relative path' => ['calendars/home/cal', 'calendars/home/cal'],
            'relative path with dot segments' => ['calendars/home/other/../cal', 'calendars/home/cal'],
            'absolute url' => ['http://localhost/calendars/home/cal', 'calendars/home/cal'],
            'reserved characters, encoded or not' => ['/calendars/home/a%40b+c', 'calendars/home/a@b+c'],
            'root' => ['/', ''],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('hrefs')]
    function testCalculateUri(string $href, string $path) {
        $this->assertSame($path, (new Server([]))->calculateUri($href));
    }

    function testCalculateUriShouldRefuseARelativePathOutOfTheBaseUri() {
        $server = new Server([]);
        $server->setBaseUri('/dav/');

        $this->assertSame('calendars/home', $server->calculateUri('dav/calendars/home'));
        $this->expectException(Forbidden::class);
        $server->calculateUri('calendars/home');
    }

    function testCalculateUriShouldRefuseATooLongHref() {
        $server = new Server([]);
        $longest = '/' . str_repeat('a', Server::MAX_HREF_LENGTH - 1);

        $this->assertSame(substr($longest, 1), $server->calculateUri($longest));
        $this->expectException(BadRequest::class);
        $server->calculateUri($longest . 'a');
    }
}
