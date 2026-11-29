import {test, defineTablerateTests} from '@yireo-tableratecommands/tablerate-commands';

/**
 * Imports table rates with yireo_tablerates:import and checks them in the shipping estimation of the Hyva cart
 *
 * See tablerate-cart-test.spec.ts for Luma
 */
test.describe('Tablerate commands (Hyva)', function () {
    defineTablerateTests('hyva');
});
