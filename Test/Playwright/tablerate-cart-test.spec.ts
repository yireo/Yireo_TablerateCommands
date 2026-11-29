import {test, defineTablerateTests} from '@yireo-tableratecommands/tablerate-commands';

/**
 * Imports table rates with yireo_tablerates:import and checks them in the shipping estimation of the Luma cart
 *
 * See tablerate-cart-hyva-test.spec.ts for Hyva
 */
test.describe('Tablerate commands (Luma)', function () {
    defineTablerateTests('luma');
});
