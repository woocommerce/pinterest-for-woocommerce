<?php

namespace Automattic\WooCommerce\Pinterest\Tests\Unit\Feed;

use ReflectionClass;
use ShippingHelpers;
use WC_Product_Variable;
use \WC_Helper_Product;
use \WC_Unit_Test_Case;

use Automattic\WooCommerce\Pinterest\Logger;
use Automattic\WooCommerce\Pinterest\ProductsXmlFeed;
use Exception;

/**
 * Feed XML file shipping column generation test class.
 *
 * @version x.x.x
 */
class Pinterest_Test_Shipping_Feed extends WC_Unit_Test_Case {

	// Holds products for the teardown action.
	private $products = array();

	/**
	 * Each test requires at least one product so lets prepare it here.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		// Feed tests that ran earlier may have left the plugin's shipping zones cache filled.
		ShippingHelpers::cleanup();

		$this->products[] = WC_Helper_Product::create_simple_product(  true, array( "regular_price" => 15 ) );
	}

	/**
	 * Delete products created for testing. And proceed with the cleanup.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		foreach( $this->products as $product ) {
			$product->delete( true );
		}
		ShippingHelpers::cleanup();
		remove_action( 'woocommerce_flat_rate_shipping_add_rate', array( static::class, 'throwExceptionDuringAddRate' ), 10 );
		remove_filter( 'woocommerce_product_needs_shipping', '__return_false' );
		remove_filter( 'woocommerce_product_needs_shipping', '__return_true' );
		remove_filter( 'woocommerce_product_needs_shipping', array( static::class, 'throwExceptionDuringNeedsShipping' ) );

		// testCatchException replaces the logger.
		Logger::$logger = null;

		// Rolls back the options, settings and products the tests saved.
		parent::tearDown();
	}

	/**
	 * Check what happens when the user has no shipping zones defined.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testNoShippingZones() {
		$xml        = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( '', $xml );
	}

	/**
	 * Single shipping zone with free shipping for all destinations.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testZoneWithFreeShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);
		ShippingHelpers::addFreeShipping( $zone );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Single shipping zone with flat rate shipping.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testZoneWithFlatRateShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * A virtual product does not ship, so the feed has no shipping for it.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testVirtualProductHasNoShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			array(
				array( 'US', 'country' ),
			)
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$product = end( $this->products );
		$product->set_virtual( true );
		$product->save();

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( $product );
		$this->assertEquals( '', $xml );
	}

	/**
	 * A virtual variation has no shipping, while a sibling variation that ships keeps it.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testVirtualVariationHasNoShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			array(
				array( 'US', 'country' ),
			)
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$variable_product = WC_Helper_Product::create_variation_product( new WC_Product_Variable() );
		$this->products[] = $variable_product;
		$children         = $variable_product->get_children();

		$virtual_variation = wc_get_product( $children[0] );
		$virtual_variation->set_virtual( true );
		$virtual_variation->save();

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( $virtual_variation );
		$this->assertEquals( '', $xml );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( wc_get_product( $children[1] ) );
		$expected = '<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>';

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * A physical product that the woocommerce_product_needs_shipping filter marks as not shipping has no shipping.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testNeedsShippingFilterRemovesShippingFromPhysicalProduct() {
		$zone = ShippingHelpers::createZoneWithLocations(
			array(
				array( 'US', 'country' ),
			)
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		add_filter( 'woocommerce_product_needs_shipping', '__return_false' );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( '', $xml );
	}

	/**
	 * A virtual product that the woocommerce_product_needs_shipping filter marks as shipping keeps its shipping.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testNeedsShippingFilterKeepsShippingForVirtualProduct() {
		$zone = ShippingHelpers::createZoneWithLocations(
			array(
				array( 'US', 'country' ),
			)
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$product = end( $this->products );
		$product->set_virtual( true );
		$product->save();

		add_filter( 'woocommerce_product_needs_shipping', '__return_true' );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( $product );
		$expected = '<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>';

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * An exception thrown by a woocommerce_product_needs_shipping callback is logged and leaves the product without shipping.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testCatchExceptionFromNeedsShippingFilter() {
		$zone = ShippingHelpers::createZoneWithLocations(
			array(
				array( 'US', 'country' ),
			)
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		add_filter( 'woocommerce_product_needs_shipping', array( static::class, 'throwExceptionDuringNeedsShipping' ) );

		// Enable logging.
		Pinterest_For_WooCommerce()::save_setting( 'enable_debug_logging', true );

		/**
		 * Mock logger object that will catch any logged messages.
		 */
		$mock_logger = new class() {

			/**
			 * Last logged message.
			 *
			 * @var string
			 */
			public static $message = '';

			/**
			 * Store the logged message.
			 *
			 * @param string $level Log level.
			 * @param string $msg   Message.
			 */
			public function log( $level, $msg ) {
				self::$message = $msg;
			}
		};

		Logger::$logger = $mock_logger;

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( '', $xml );

		$this->assertEquals(
			"There was an error in shipping information generation for the feed file:\nNeeds shipping check failed.",
			$mock_logger::$message
		);
	}

	/**
	 * Throw from a woocommerce_product_needs_shipping callback.
	 *
	 * @throws Exception Always.
	 */
	public static function throwExceptionDuringNeedsShipping() {
		throw new Exception( 'Needs shipping check failed.' );
	}

	/**
	 * Single shipping zone that has multiple countries and free shipping method.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testZoneWithMultipleCountriesAndFreeShipping(){
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country'],
				['GB', 'country'],
				['IT', 'country'],
			]
		);
		$zone->add_shipping_method( 'free_shipping' );
		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>GB</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>IT</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Single zone with that has a country with state as location and flat rate shipping.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testZoneWithSingleCountryAndStateAndFlatRateShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US:CA', 'state']
			]
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:region>CA</g:region>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>";
		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Single shipping zone with a continent and flat rate shipping.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testZoneWithContinentAndFlatRateShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['NA', 'continent']
			]
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>CA</g:country>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>MX</g:country>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Zone that has a country that is not supported.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testNotSupportedCountries() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['PK', 'country']
			]
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( '', $xml );
	}

	/**
	 * Zone that has a location with a post code.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testIfZonesWithPostCodeAreDiscarded() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country'],
				['902010', 'postcode'],
			]
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( '', $xml );
	}

	/**
	 * Zone with free shipping with a minimum required purchase and product that satisfies the condition.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testFreeShippingWithMinimumSetAndMet() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);
		ShippingHelpers::addFreeShippingWithMinimumOrderAmount( $zone, 10 );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * A composite with an empty container price meets a free shipping minimum through its composite price.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testCompositeMeetsFreeShippingMinimumWithCompositePrice() {
		$zone = ShippingHelpers::createZoneWithLocations(
			array(
				array( 'US', 'country' ),
			)
		);
		ShippingHelpers::addFreeShippingWithMinimumOrderAmount( $zone, 50 );

		$this->products[] = \CompositeProductStub::create( '60', '60' );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = '<g:shipping>
				<g:country>US</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>';

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Zone with free shipping with a minimum required purchase and product that does not satisfies the condition.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testFreeShippingWithMinimumSetAndNotMet() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);
		ShippingHelpers::addFreeShippingWithMinimumOrderAmount( $zone, 20 );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( '', $xml );
	}

	/**
	 * Check if we discard Free shipping method that has other requirements ( coupon ) than minimum purchase value.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testFreeShippingWithSettingsOtherThanMinimumIsDiscarded() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);
		ShippingHelpers::addFreeShippingWithCouponRequirement( $zone, 5 );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( '', $xml );
	}

	/**
	 * Flat rate shipping with no class cost.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testFlatRateShippingWithNoClassCost() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);

		/**
		 * Shipping class needs to be defined before we add shipping method.
		 * Without that the shipping class does not process the shipping classes when it is saved.
		 */
		ShippingHelpers::addShippingClass( 'heavy' );
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone, 19, '10 * [qty]' );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>29.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Flat rate shipping with no class cost and no class defined in WC.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testFlatRateShippingWithClassCostNoClassSet() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);

		/**
		 * Shipping class needs to be defined before we add shipping method.
		 * Without that the shipping class does not process the shipping classes when it is saved.
		 */
		$class_id = ShippingHelpers::addShippingClass( 'medium' );
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone, 15, null, array( $class_id => 17 ) );

		// Product has no class set.
		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>15.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Flat rate shipping with class cost.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testFlatRateShippingWithClassCostClassSet() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);

		/**
		 * Shipping class needs to be defined before we add shipping method.
		 * Without that the shipping class does not process the shipping classes when it is saved.
		 */
		$class_id = ShippingHelpers::addShippingClass( 'medium' );
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone, 15, null, array( $class_id => 17 ) );

		// Product has the shipping class set.
		$product = end( $this->products ) ;
		$product->set_shipping_class_id( $class_id );
		$product->save();

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>32.00 USD</g:price>
			</g:shipping>";
		$this->assertEquals( $expected, $xml );
	}

	/**
	 * No duplicate locations.
	 * The continent NA location includes 'US' so we test if we don't end up with two US entries.
	 *
	 * @group feed
	 * @group shipping
	 *
	 */
	public function testLocationHasNoDuplicateEntries() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['NA', 'continent'],
				['US', 'country'],
			]
		);
		ShippingHelpers::addFreeShipping( $zone );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>CA</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>MX</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>US</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Mixing of country and the same country with state.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testMixedStateAndCountryLocation() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US:CA', 'state'],
				['US', 'country'],
			]
		);
		ShippingHelpers::addFreeShipping( $zone );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>US</g:country>
				<g:region>CA</g:region>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Single zone, variable product and free shipping with minimum order value.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testFreeShippingVariableProductWithMinimumOrder() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country'],
			]
		);
		ShippingHelpers::addFreeShippingWithMinimumOrderAmount( $zone, 12 );

		// By passing manually created Variable Product the create_variation_product will add children to it.
		$product           = new WC_Product_Variable();
		$variation_product = WC_Helper_Product::create_variation_product( $product );

		// create_variation_product creates multiple children, picking first one's cost is 10 ( per create_variation_product )
		$child_id_0    = $variation_product->get_children()[0];
		$child_product = wc_get_product( $child_id_0 );
		$xml = $this->ProductsXmlFeed__get_property_g_shipping( $child_product );
		$this->assertEquals( '', $xml );

		// create_variation_product creates multiple children, picking first one's cost is 15 ( per create_variation_product )
		$child_id_1    = $variation_product->get_children()[1];
		$child_product = wc_get_product( $child_id_1 );
		$xml = $this->ProductsXmlFeed__get_property_g_shipping( $child_product );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Free shipping</g:service>
				<g:price>0.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Shipping tax calculation.
	 *
	 * @group feed
	 * @group shipping
	 */
	public function testTaxCalculationOnShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country'],
			]
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone, 10 );

		update_option( 'woocommerce_calc_taxes', 'no' );

		ShippingHelpers::addTaxRate( '', '', '20', '1' );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>10.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );

		// Enable tax calculations.
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>12.00 USD</g:price>
			</g:shipping>";
		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Shipping calculation if defined tax rate is not applicable to shipping.
	 *
	 * @group feed
	 * @group shipping
	 * @group shipping_tax
	 */
	public function testTaxCalculationOnShippingTaxRateNotApplicableToShipping() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country'],
			]
		);

		ShippingHelpers::addFlatRateShippingMethodToZone( $zone, 10 );

		ShippingHelpers::addTaxRate( '', '', '20', '0' );

		update_option( 'woocommerce_calc_taxes', 'no' );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>10.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );

		// Enable tax calculations. We still should see flat rate original cost bc tax rate is not applicable to shipping.
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$this->assertEquals( $expected, $xml );
	}

	/**
	 * Tax calculation when tax specifies a country.
	 *
	 * @group feed
	 * @group shipping
	 * @group shipping_tax
	 */
	public function testTaxCalculationsAreOnlyAppliedToMatchingCountries() {
		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country'],
				['CA', 'country']
			]
		);
		ShippingHelpers::addFlatRateShippingMethodToZone( $zone, 10 );

		ShippingHelpers::addTaxRate( 'CA', '', '20.0000', '1' );

		update_option( 'woocommerce_calc_taxes', 'yes' );

		$xml      = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );
		$expected = "<g:shipping>
				<g:country>US</g:country>
				<g:service>Flat rate</g:service>
				<g:price>10.00 USD</g:price>
			</g:shipping>
			<g:shipping>
				<g:country>CA</g:country>
				<g:service>Flat rate</g:service>
				<g:price>12.00 USD</g:price>
			</g:shipping>";

		$this->assertEquals( $expected, $xml );

	}

	/**
	 * @group exception
	 *
	 * @return void
	 */
	public function testCatchException() {

		add_action( 'woocommerce_flat_rate_shipping_add_rate', array( static::class, 'throwExceptionDuringAddRate' ), 10 );

		$zone = ShippingHelpers::createZoneWithLocations(
			[
				['US', 'country']
			]
		);

		ShippingHelpers::addFlatRateShippingMethodToZone( $zone );

		// Enable logging.
		Pinterest_For_WooCommerce()::save_setting( 'enable_debug_logging', true );

		/**
		 * Mock logger object that will catch any logged messages.
		 */
		$mock_logger = new class {

			static $message = '';
			public function log( $level, $msg )
			{
				self::$message = $msg;
			}
		};

		Logger::$logger = $mock_logger;

		$xml = $this->ProductsXmlFeed__get_property_g_shipping( end( $this->products ) );

		// XML has no output;
		$this->assertEquals( '', $xml );

		// Exception was caught and logged;
		$this->assertEquals( "There was an error in shipping information generation for the feed file:\nAdding rates failed.", $mock_logger::$message );
	}

	public static function throwExceptionDuringAddRate() {
		throw new Exception( 'Adding rates failed.' );
	}

	/**
	 * Helper function for extracting the static private members of the ProductsXmlFeed class.
	 * Gets the property method then just pass the product and voila.
	 *
	 * @param string $attribute
	 * @return function
	 */
	private function ProductsXmlFeed__get_property_g_shipping( $product ) {
		$method = ( new ReflectionClass( ProductsXmlFeed::class ) )->getMethod( 'get_property_g_shipping' );
		$method->setAccessible( true );
		$value = $method->invoke( null, $product, 'g:shipping');
		return $value;
	}

}

