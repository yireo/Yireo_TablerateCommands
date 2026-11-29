<?php declare(strict_types=1);

namespace Yireo\TablerateCommands\Test\Integration\Console\Command;

use Magento\Framework\Console\CommandListInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Yireo\TablerateCommands\Console\Command\TablerateListCommand;
use Yireo\TablerateCommands\Test\Integration\TablerateTestTrait;

/**
 * @magentoDbIsolation disabled
 */
class TablerateListCommandTest extends TestCase
{
    use TablerateTestTrait;

    public function testListsTablerates(): void
    {
        $this->addTablerate(0, 'DE', '*', 8);
        $this->addTablerate(1, 'NL', '1234', 9);

        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('DE', $commandTester->getDisplay());
        $this->assertStringContainsString('1234', $commandTester->getDisplay());
    }

    public function testFiltersByWebsite(): void
    {
        $this->addTablerate(0, 'DE', '*', 8);
        $this->addTablerate(1, 'NL', '1234', 9);

        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute(['--website_id' => '1']);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringNotContainsString('DE', $commandTester->getDisplay());
        $this->assertStringContainsString('1234', $commandTester->getDisplay());
    }

    public function testCommandIsRegistered(): void
    {
        $commands = Bootstrap::getObjectManager()->get(CommandListInterface::class)->getCommands();
        $command = $commands['Yireo_TablerateCommands::tableRatesList'] ?? null;

        $this->assertInstanceOf(TablerateListCommand::class, $command);
        $this->assertSame('yireo_tablerates:list', $command->getName());
    }

    public function testListsAllPages(): void
    {
        for ($i = 1; $i <= 501; $i++) {
            $this->addTablerate(1, 'NL', (string)$i, 9);
        }

        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertSame(501, preg_match_all('/^\|\s*\d+\s*\|/m', $commandTester->getDisplay()));
        $this->assertMatchesRegularExpression('/\|\s*NL\s*\|\s*0\s*\|\s*501\s*\|/', $commandTester->getDisplay());
    }

    public function testShowsEmptyTable(): void
    {
        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Condition Name', $commandTester->getDisplay());
        $this->assertSame(0, preg_match_all('/^\|\s*\d+\s*\|/m', $commandTester->getDisplay()));
    }

    public function testRejectsNegativeWebsite(): void
    {
        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute(['--website_id' => '-1']);

        $this->assertSame(Command::INVALID, $commandTester->getStatusCode());
        $this->assertStringContainsString('Website ID must be a positive number', $commandTester->getDisplay());
    }

    public function testTrimsWebsiteId(): void
    {
        $this->addTablerate(0, 'DE', '*', 8);
        $this->addTablerate(1, 'NL', '1234', 9);

        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute(['--website_id' => ' 1 ']);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringNotContainsString('DE', $commandTester->getDisplay());
        $this->assertStringContainsString('1234', $commandTester->getDisplay());
    }

    public function testRejectsInvalidWebsite(): void
    {
        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute(['--website_id' => '1 OR 1=1']);

        $this->assertSame(Command::INVALID, $commandTester->getStatusCode());
    }

    public function testEscapesConsoleMarkupAndControlCharacters(): void
    {
        $this->addTablerate(1, 'NL', "<error>\x1b[", 9);

        $commandTester = $this->getCommandTester(TablerateListCommand::class);
        $commandTester->execute([]);

        $this->assertStringContainsString('<error>[', $commandTester->getDisplay());
        $this->assertStringNotContainsString("\x1b", $commandTester->getDisplay());
    }
}
