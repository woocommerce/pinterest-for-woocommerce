/**
 * External dependencies
 */
import { recordEvent } from '@woocommerce/tracks';
import { __, sprintf } from '@wordpress/i18n';
import { useSelect, useDispatch } from '@wordpress/data';
import { createInterpolateElement } from '@wordpress/element';
import { Icon, trendingUp as trendingUpIcon } from '@wordpress/icons';
import {
	Card,
	CardHeader,
	Notice,
	CardFooter,
	ExternalLink,
	Flex,
	FlexItem,
	__experimentalText as Text, // eslint-disable-line @wordpress/no-unsafe-wp-apis --- _experimentalText unlikely to change/disappear and also used by WC Core
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { REPORTS_STORE_NAME } from '../data';
import SyncStateSummary from './SyncStateSummary';
import SyncStateTable from './SyncStateTable';
import { useSettingsSelect } from '../../setup-guide/app/helpers/effects';

/**
 * Clicking on the "Pinterest ads manager" link.
 *
 * @event wcadmin_pfw_ads_manager_link_click
 */

/**
 * Catalog sync state overview component.
 *
 * @fires wcadmin_pfw_ads_manager_link_click
 * @return {JSX.Element} Rendered component.
 */
const SyncState = () => {
	const feedState = useSelect( ( select ) =>
		select( REPORTS_STORE_NAME ).getFeedState()
	);

	const error = useSelect( ( select ) =>
		select( REPORTS_STORE_NAME ).getReportsRequestingError( 'feed_state' )
	);
	const { invalidateResolution } = useDispatch( REPORTS_STORE_NAME );

	const hasAvailableCredits =
		useSettingsSelect()?.account_data?.available_discounts?.marketing_offer
			?.remaining_discount;

	const availableCredits = sprintf(
		/* translators: %s credits value with currency formatted using wc_price */
		__(
			'You have %s of free ad credits left to use',
			'pinterest-for-woocommerce'
		),
		new window.DOMParser().parseFromString(
			String( hasAvailableCredits ?? '' ),
			'text/html'
		).body.textContent
	);

	return (
		<Card className="woocommerce-table pinterest-for-woocommerce-catalog-sync__state">
			<CardHeader>
				<Text variant="title.small" as="h2">
					{ __( 'Overview', 'pinterest-for-woocommerce' ) }
				</Text>
			</CardHeader>
			{ error ? (
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __(
								'Try again',
								'pinterest-for-woocommerce'
							),
							onClick: () =>
								invalidateResolution( 'getFeedState', [] ),
						},
					] }
				>
					{ __(
						'Unable to load the catalog overview.',
						'pinterest-for-woocommerce'
					) }
				</Notice>
			) : (
				<>
					{ typeof feedState?.overview_notice === 'string' &&
						feedState.overview_notice && (
							<Notice
								status="info"
								isDismissible={ false }
								className="pinterest-for-woocommerce-catalog-sync__state-notice"
							>
								{ feedState.overview_notice }
							</Notice>
						) }
					<SyncStateSummary overview={ feedState?.overview } />
					<SyncStateTable workflow={ feedState?.workflow } />
				</>
			) }
			<CardFooter justify="flex-start">
				<Icon icon={ trendingUpIcon } />
				<Flex
					direction={ 'column' }
					className="pinterest-for-woocommerce-catalog-sync__state-footer"
				>
					<FlexItem>
						<Text>
							{ createInterpolateElement(
								__(
									'Create ads to increase your reach with the <adsManagerLink>Pinterest ads manager</adsManagerLink>',
									'pinterest-for-woocommerce'
								),
								{
									adsManagerLink: (
										<ExternalLink
											href={
												wcSettings
													.pinterest_for_woocommerce
													.pinterestLinks.adsManager
											}
											onClick={ () => {
												recordEvent(
													'pfw_ads_manager_link_click'
												);
											} }
										/>
									),
								}
							) }
						</Text>
					</FlexItem>
					{ hasAvailableCredits && (
						<FlexItem>
							<Text className="pinterest-for-woocommerce-catalog-sync__state-footer-credits">
								{ availableCredits }
							</Text>
						</FlexItem>
					) }
				</Flex>
			</CardFooter>
		</Card>
	);
};

export default SyncState;
