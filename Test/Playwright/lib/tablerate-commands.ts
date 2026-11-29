import {test, expect, Locator, Page} from '@playwright/test';
import {spawnSync} from 'child_process';
import {writeFileSync} from 'fs';

export {test, expect};

export const HYVA_THEME = 'Hyva/default-csp';
export const LUMA_THEME = 'Magento/luma';

export type Theme = 'luma' | 'hyva';

export type Destination = {
    country: string,
    region?: string,
    postcode?: string,
};

const SKU = 'tablerate-commands-product';

const CSV_FILE = 'var/yireo-tablerate-commands-playwright.csv';

/**
 * The same CSV is imported by every test, so tests running in parallel always see the same table rates
 *
 * The region code "tx" is lowercase on purpose, to verify that region codes are matched case-insensitively
 */
const CSV = [
    'Country,Region/State,ZIP/Postal Code,Order Subtotal (and above),Shipping Price,Shipping Cost',
    'NL,*,*,0,5,0',
    'NL,*,*,50,2,0',
    'US,tx,78701,0,7,0',
    'US,TX,*,0,9,0',
    '*,*,*,100,0,0',
].join('\n') + '\n';

const token = () => process.env.TEST_TOKEN;

const magentoRoot = () => process.env.MAGENTO_ROOT || '/tmp/magento';

const phpContainer = () => (process.env.PHP_CONTAINER ?? '').trim();

/**
 * Run bin/magento: Through `docker exec` when PHP lives in another container (PHP_CONTAINER, GitHub Actions),
 * otherwise directly (Hersir, where the Playwright container shares the Magento volume and has PHP)
 */
export function runMagento(args: string[]): { status: number, output: string } {
    const magentoArgs = ['-d', 'memory_limit=-1', magentoRoot() + '/bin/magento', ...args, '--no-ansi'];

    const result = phpContainer()
        ? spawnSync('docker', ['exec', '-u', 'root', '-w', magentoRoot(), phpContainer(), 'php', ...magentoArgs], {encoding: 'utf8'})
        : spawnSync('php', magentoArgs, {encoding: 'utf8', cwd: magentoRoot()});

    if (result.error) {
        throw result.error;
    }

    return {status: result.status ?? 1, output: (result.stdout ?? '') + (result.stderr ?? '')};
}

/**
 * Write a file into the Magento root of the container that runs PHP
 */
function writeMagentoFile(file: string, content: string) {
    const path = magentoRoot() + '/' + file;
    if (!phpContainer()) {
        writeFileSync(path, content);
        return;
    }

    const result = spawnSync('docker', ['exec', '-i', '-u', 'root', phpContainer(), 'sh', '-c', 'cat > "$0"', path], {
        input: content,
        encoding: 'utf8',
    });
    expect(result.status, result.stderr).toBe(0);
}

export function importTablerates() {
    writeMagentoFile(CSV_FILE, CSV);

    const result = runMagento(['yireo_tablerates:import', '1', magentoRoot() + '/' + CSV_FILE, '--overwrite']);
    expect(result.status, result.output).toBe(0);
    expect(result.output).toContain('Imported 5 tablerates');
}

/**
 * Configure the store via the Loki_FunctionalTests endpoint
 *
 * The endpoint falls back to Magento/luma whenever `theme` is missing, so the theme is passed every time
 */
export async function configureStore(page: Page, theme: Theme) {
    const themeName = theme === 'hyva' ? HYVA_THEME : LUMA_THEME;
    const response = await page.request.post('/loki_functional_tests/index/configure?token=' + token(), {
        form: {
            config: JSON.stringify({
                theme: themeName,
                product: {sku: SKU, name: 'TablerateCommands Product', price: 10, tax_class_id: 0},
                config: {
                    'carriers/tablerate/active': 1,
                    'carriers/tablerate/condition_name': 'package_value_with_discount',
                    'carriers/flatrate/active': 1,
                },
            }),
        },
    });

    const body = await response.text();
    let data: any;
    try {
        data = JSON.parse(body);
    } catch (error) {
        throw new Error(`Configure endpoint returned no JSON (status ${response.status()}): ${body.slice(0, 500)}`);
    }

    const errors: string[] = [...(data.error ? [String(data.error)] : []), ...(data.result?.theme?.errors ?? [])];
    if (theme === 'hyva') {
        test.skip(errors.some(error => error.includes('not found')), `Hyvä theme "${HYVA_THEME}" is not installed`);
    }

    if (errors.length > 0) {
        throw new Error('Configure error: ' + errors.join(', '));
    }
}

export async function openCart(page: Page, theme: Theme, qty: number) {
    await configureStore(page, theme);
    importTablerates();

    const response = await page.goto('/loki_functional_tests/index/addtocart?qty=' + qty + '&token='
        + encodeURIComponent(token() ?? '') + '&config=' + encodeURIComponent(JSON.stringify({sku: SKU})));
    expect(response?.ok(), 'Add to cart response').toBeTruthy();

    await page.goto('/checkout/cart/');
    await expect(page.locator('#block-shipping')).toBeVisible({timeout: 30000});
    await page.waitForLoadState('networkidle');
}

/**
 * Open the shipping estimation, which both themes remember as opened or closed in the browser storage
 */
async function openEstimator(page: Page, theme: Theme): Promise<Locator> {
    if (theme === 'hyva') {
        if (!await page.locator('#block-shipping').evaluate(element => (element as HTMLDetailsElement).open)) {
            await page.locator('#block-shipping summary').click();
        }
    } else {
        const title = page.locator('#block-shipping [data-role="title"]');
        await expect(title).toHaveAttribute('aria-expanded', /true|false/, {timeout: 30000});
        if (await title.getAttribute('aria-expanded') !== 'true') {
            await title.click();
        }
    }

    const form = page.locator('#shipping-zip-form');
    await expect(form.locator('select[name="country_id"]')).toBeVisible({timeout: 30000});
    await expect(form.locator('select[name="country_id"] option[value="NL"]')).toBeAttached({timeout: 30000});

    return form;
}

/**
 * Wait for a shipping estimation request whose address matches, because Luma posts `country_id` and `region_id`
 * while Hyva posts `countryId` and `regionId`
 */
function waitForEstimation(page: Page, matches: (address: Record<string, any>) => boolean) {
    return page.waitForResponse(response => response.url().includes('/estimate-shipping-methods')
        && matches(response.request().postDataJSON()?.address ?? {}), {timeout: 30000});
}

/**
 * Fill in the destination step by step, waiting for the estimation of each step: The estimation of a previous step
 * otherwise resets the fields of the next step
 */
export async function estimateShipping(page: Page, theme: Theme, destination: Destination) {
    const form = await openEstimator(page, theme);

    const country = form.locator('select[name="country_id"]');
    if (await country.inputValue() !== destination.country) {
        const estimation = waitForEstimation(page, address => (address.country_id ?? address.countryId) === destination.country);
        await country.selectOption(destination.country);
        await estimation;
    }

    const region = form.locator('select[name="region_id"]');
    if (destination.region) {
        const option = region.locator('option', {hasText: destination.region});
        await expect(option).toBeAttached();
        const regionId = await option.getAttribute('value');
        const estimation = waitForEstimation(page, address => String(address.region_id ?? address.regionId) === regionId);
        await region.selectOption(regionId!);
        await estimation;
    }

    const postcode = form.locator('input[name="postcode"]');
    if (destination.postcode) {
        const estimation = waitForEstimation(page, address => address.postcode === destination.postcode);
        await postcode.fill(destination.postcode);
        await postcode.press('Tab');
        await estimation;
    }

    await page.waitForLoadState('networkidle');
    await expect(country).toHaveValue(destination.country);
    if (destination.region) {
        await expect(region.locator('option:checked')).toHaveText(destination.region);
    }
    if (destination.postcode) {
        await expect(postcode).toHaveValue(destination.postcode);
    }
}

/**
 * The shipping rate of the table rate carrier (with method code "bestway") in the shipping estimation of the cart
 */
export function tablerateRate(page: Page, theme: Theme): Locator {
    if (theme === 'hyva') {
        return page.locator('#block-shipping label').filter({has: page.locator('input[value="tablerate_bestway"]')});
    }

    return page.locator('#co-shipping-method-form .item-options .field.choice')
        .filter({has: page.locator('input[value="tablerate_bestway"]')});
}

/**
 * Wait for the shipping estimation to show a rate of a carrier other than the table rate carrier, so that the absence
 * of a table rate can be checked safely
 */
function anyRate(page: Page): Locator {
    return page.locator('#block-shipping input[type="radio"][value="flatrate_flatrate"]');
}

/**
 * A price without its currency symbol, because the currency of the shop differs per environment
 */
const price = (amount: number): RegExp => new RegExp(`(^|[^\\d.,])${amount}[.,]00(?!\\d)`);

export function defineTablerateTests(theme: Theme) {
    test('shows the table rate for the destination country', async function ({page}) {
        await openCart(page, theme, 1);
        await estimateShipping(page, theme, {country: 'NL'});

        await expect(tablerateRate(page, theme)).toContainText(price(5), {timeout: 30000});
    });

    test('shows the table rate for the order subtotal threshold', async function ({page}) {
        await openCart(page, theme, 5);
        await estimateShipping(page, theme, {country: 'NL'});

        await expect(tablerateRate(page, theme)).toContainText(price(2), {timeout: 30000});
    });

    test('shows the table rate for an imported lowercase region code and postcode', async function ({page}) {
        await openCart(page, theme, 1);
        await estimateShipping(page, theme, {country: 'US', region: 'Texas', postcode: '78701'});

        await expect(tablerateRate(page, theme)).toContainText(price(7), {timeout: 30000});
    });

    test('shows the table rate of the region for any other postcode', async function ({page}) {
        await openCart(page, theme, 1);
        await estimateShipping(page, theme, {country: 'US', region: 'Texas', postcode: '78702'});

        await expect(tablerateRate(page, theme)).toContainText(price(9), {timeout: 30000});
    });

    test('does not show a table rate for a destination without table rate', async function ({page}) {
        await openCart(page, theme, 1);
        await estimateShipping(page, theme, {country: 'DE'});

        await expect(anyRate(page)).toBeAttached({timeout: 30000});
        await expect(tablerateRate(page, theme)).toHaveCount(0);
    });

    test('shows the table rate of the wildcard country above its subtotal threshold', async function ({page}) {
        await openCart(page, theme, 10);
        await estimateShipping(page, theme, {country: 'DE'});

        await expect(tablerateRate(page, theme)).toContainText(price(0), {timeout: 30000});
    });
}
