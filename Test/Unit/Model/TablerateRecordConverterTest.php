<?php declare(strict_types=1);

namespace Yireo\TablerateCommands\Test\Unit\Model;

use ArrayIterator;
use InvalidArgumentException;
use Magento\Directory\Model\ResourceModel\Country\Collection as CountryCollection;
use Magento\Directory\Model\ResourceModel\Country\CollectionFactory as CountryCollectionFactory;
use Magento\Directory\Model\ResourceModel\Region\Collection as RegionCollection;
use Magento\Directory\Model\ResourceModel\Region\CollectionFactory as RegionCollectionFactory;
use Magento\Framework\DataObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yireo\TablerateCommands\Model\TablerateRecordConverter;

class TablerateRecordConverterTest extends TestCase
{
    private const REGIONS = [
        'US' => [['region_id' => 12, 'code' => 'CA'], ['region_id' => 57, 'code' => 'TX']],
        'NL' => [],
    ];

    private CountryCollectionFactory&MockObject $countryCollectionFactory;
    private RegionCollectionFactory&MockObject $regionCollectionFactory;

    protected function setUp(): void
    {
        $countryCollection = $this->createMock(CountryCollection::class);
        $countryCollection->method('getIterator')->willReturnCallback(fn () => new ArrayIterator([
            new DataObject(['country_id' => 'NL', 'iso3_code' => 'NLD']),
            new DataObject(['country_id' => 'US', 'iso3_code' => 'USA']),
            new DataObject(['country_id' => 'XK', 'iso3_code' => '']),
        ]));

        $this->countryCollectionFactory = $this->createMock(CountryCollectionFactory::class);
        $this->countryCollectionFactory->method('create')->willReturn($countryCollection);

        $this->regionCollectionFactory = $this->createMock(RegionCollectionFactory::class);
        $this->regionCollectionFactory->method('create')->willReturnCallback(function () {
            $countryId = '';
            $regionCollection = $this->createMock(RegionCollection::class);
            $regionCollection->method('addCountryFilter')->willReturnCallback(
                function (string $id) use (&$countryId, $regionCollection) {
                    $countryId = $id;

                    return $regionCollection;
                }
            );
            $regionCollection->method('getIterator')->willReturnCallback(function () use (&$countryId) {
                return new ArrayIterator(
                    array_map(fn (array $region) => new DataObject($region), self::REGIONS[$countryId] ?? [])
                );
            });

            return $regionCollection;
        });
    }

    public function testConvertReturnsColumnsInOrder(): void
    {
        $row = $this->getConverter()->convert(['US', 'TX', '78701', '10.5', '7.25', '1'], 3, 'package_weight');

        $this->assertCount(count(TablerateRecordConverter::COLUMNS), $row);
        $this->assertSame([3, 'US', 57, '78701', 'package_weight', '10.5', '7.25', '1'], $row);
    }

    #[DataProvider('getCountryIds')]
    public function testCountryIds(string $countryId, string $expected): void
    {
        $this->assertSame($expected, $this->convert([$countryId])[1]);
    }

    public static function getCountryIds(): array
    {
        return [
            'wildcard' => ['*', '0'],
            'zero' => ['0', '0'],
            'iso2' => ['NL', 'NL'],
            'iso2 lowercase' => ['nl', 'NL'],
            'iso3' => ['NLD', 'NL'],
            'iso3 lowercase' => ['usa', 'US'],
            'without iso3' => ['XK', 'XK'],
        ];
    }

    #[DataProvider('getUnknownCountryIds')]
    public function testUnknownCountryThrows(string $countryId): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown country');
        $this->convert([$countryId]);
    }

    public static function getUnknownCountryIds(): array
    {
        return [
            'iso2' => ['XX'],
            'iso3' => ['XXX'],
            'empty' => [''],
        ];
    }

    #[DataProvider('getRegions')]
    public function testRegionIds(string $countryId, string $region, int $expected): void
    {
        $this->assertSame($expected, $this->convert([$countryId, $region])[2]);
    }

    public static function getRegions(): array
    {
        return [
            'wildcard' => ['US', '*', 0],
            'empty' => ['US', '', 0],
            'zero' => ['US', '0', 0],
            'code' => ['US', 'CA', 12],
            'code lowercase' => ['US', 'ca', 12],
            'code mixed case' => ['US', 'Tx', 57],
            'id' => ['US', '12', 12],
            'wildcard country' => ['*', '*', 0],
        ];
    }

    #[DataProvider('getUnknownRegions')]
    public function testUnknownRegionThrows(string $countryId, string $region): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown region');
        $this->convert([$countryId, $region]);
    }

    public static function getUnknownRegions(): array
    {
        return [
            'unknown code' => ['US', 'XX'],
            'unknown id' => ['US', '999'],
            'region of other country' => ['NL', 'CA'],
            'region for wildcard country' => ['*', 'CA'],
        ];
    }

    public function testWildcardCountrySkipsRegionLookup(): void
    {
        $this->regionCollectionFactory->expects($this->never())->method('create');
        $this->expectException(InvalidArgumentException::class);

        $this->convert(['*', 'CA']);
    }

    public function testLookupsAreCached(): void
    {
        $this->countryCollectionFactory->expects($this->once())->method('create');
        $this->regionCollectionFactory->expects($this->once())->method('create');

        $converter = $this->getConverter();
        $converter->convert(['US', 'CA'], 1, 'package_weight');
        $converter->convert(['US', 'TX'], 1, 'package_weight');
        $converter->convert(['NL', '*'], 1, 'package_weight');
        $converter->convert(['NLD', '*'], 1, 'package_weight');
    }

    #[DataProvider('getZips')]
    public function testZip(string $zip, string $expected): void
    {
        $this->assertSame($expected, $this->convert(['NL', '*', $zip])[3]);
    }

    public static function getZips(): array
    {
        return [
            'empty' => ['', '*'],
            'wildcard' => ['*', '*'],
            'ten characters' => ['1234567890', '1234567890'],
            'ten multibyte characters' => ['ÄÖÜäöüßÉÈÊ', 'ÄÖÜäöüßÉÈÊ'],
        ];
    }

    public function testZipLongerThanTenCharactersThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('longer than 10 characters');
        $this->convert(['NL', '*', '12345678901']);
    }

    #[DataProvider('getDecimals')]
    public function testDecimals(string $value, string $expected): void
    {
        $this->assertSame([$expected, $expected, $expected], array_slice($this->convert(['NL', '*', '*', $value, $value, $value]), 5));
    }

    public static function getDecimals(): array
    {
        return [
            'empty' => ['', '0'],
            'zero' => ['0', '0'],
            'decimal' => ['10.5', '10.5'],
            'maximum' => ['99999999.9999', '99999999.9999'],
        ];
    }

    #[DataProvider('getInvalidDecimals')]
    public function testInvalidDecimalsThrow(int $column, string $value, string $label): void
    {
        $record = ['NL', '*', '*', '0', '0', '0'];
        $record[$column] = $value;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value "'.$value.'" for "'.$label.'"');
        $this->convert($record);
    }

    public static function getInvalidDecimals(): array
    {
        return [
            'negative subtotal' => [3, '-1', 'Order Subtotal (and above)'],
            'too large price' => [4, '100000000', 'Shipping Price'],
            'text cost' => [5, 'abc', 'Shipping Cost'],
            'formula subtotal' => [3, '=1+1', 'Order Subtotal (and above)'],
        ];
    }

    public function testFieldsAreTrimmedAndNonScalarIgnored(): void
    {
        $row = $this->convert([" nl\t", "\x00*\n", ['1234'], ' 5 ', null, '1']);

        $this->assertSame([1, 'NL', 0, '*', 'package_weight', '5', '0', '1'], $row);
    }

    public function testAssociativeAndShortRecords(): void
    {
        $this->assertSame(
            [1, 'US', 12, '90210', 'package_weight', '1', '2', '3'],
            $this->convert([
                'Country' => 'US',
                'Region/State' => 'CA',
                'ZIP/Postal Code' => '90210',
                'Order Subtotal (and above)' => '1',
                'Shipping Price' => '2',
                'Shipping Cost' => '3',
            ])
        );

        $this->assertSame([1, 'NL', 0, '*', 'package_weight', '0', '0', '0'], $this->convert(['NL']));
    }

    private function convert(array $record): array
    {
        return $this->getConverter()->convert($record, 1, 'package_weight');
    }

    private function getConverter(): TablerateRecordConverter
    {
        return new TablerateRecordConverter($this->countryCollectionFactory, $this->regionCollectionFactory);
    }
}
