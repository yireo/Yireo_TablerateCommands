<?php declare(strict_types=1);

namespace Yireo\TablerateCommands\Test\Integration;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

trait TablerateTestTrait
{
    private array $backupRows = [];
    private string $tmpFolder = '';

    protected function setUp(): void
    {
        $this->backupRows = $this->getConnection()->fetchAll(
            $this->getConnection()->select()->from($this->getTable())
        );
        $this->getConnection()->delete($this->getTable());

        $this->tmpFolder = sys_get_temp_dir().'/yireo-tablerate-commands-'.uniqid();
        mkdir($this->tmpFolder, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->getConnection()->delete($this->getTable());
        if (!empty($this->backupRows)) {
            $this->getConnection()->insertMultiple($this->getTable(), $this->backupRows);
        }

        foreach (glob($this->tmpFolder.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->tmpFolder);
    }

    private function getCommandTester(string $commandClass): CommandTester
    {
        /** @var Command $command */
        $command = Bootstrap::getObjectManager()->create($commandClass);

        return new CommandTester($command);
    }

    private function addTablerate(
        int $websiteId,
        string $countryId,
        string $zip,
        float $price,
        int $regionId = 0,
        string $conditionName = 'package_weight',
        float $conditionValue = 0
    ): void {
        $this->getConnection()->insert($this->getTable(), [
            'website_id' => $websiteId,
            'dest_country_id' => $countryId,
            'dest_region_id' => $regionId,
            'dest_zip' => $zip,
            'condition_name' => $conditionName,
            'condition_value' => $conditionValue,
            'price' => $price,
            'cost' => 0,
        ]);
    }

    private function getConditionNames(int $websiteId): array
    {
        $select = $this->getConnection()->select()
            ->from($this->getTable(), ['condition_name', 'dest_country_id', 'price'])
            ->where('website_id = ?', $websiteId)
            ->order('pk ASC');

        return array_map(
            fn (array $row) => [(string)$row['condition_name'], (string)$row['dest_country_id'], (float)$row['price']],
            $this->getConnection()->fetchAll($select)
        );
    }

    private function getTablerates(int $websiteId): array
    {
        $select = $this->getConnection()->select()
            ->from($this->getTable(), ['dest_country_id', 'dest_region_id', 'dest_zip', 'condition_value', 'price', 'cost'])
            ->where('website_id = ?', $websiteId)
            ->order('pk ASC');

        return $this->getConnection()->fetchAll($select);
    }

    private function getConnection(): AdapterInterface
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
    }

    private function getTable(): string
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getTableName('shipping_tablerate');
    }
}
