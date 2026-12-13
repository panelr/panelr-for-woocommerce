<?php
/**
 * The plan boxes on the page of a product that is sold with a plan: for each
 * plan a service box, then a plan box.
 * Override: woocommerce/panelr/shop/chooser.php
 *
 * @var array  $fixed      services a plan must be chosen on: {id, name, plans: [{id, text}]}
 * @var array  $optional   services the customer may choose from, same shape
 * @var bool   $must_pick  the product is sold only with a plan and no service is a must
 * @var bool   $more       a plan may be added from more than one of the optional services
 * @var string $plan_word  the store's word for a plan
 * @var int[]  $posted     the plans sent with the form, after a refused add
 */
defined('ABSPATH') || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- this file is included inside wc_get_template(); its variables are local, not global

$plan_lower   = strtolower($plan_word);
$service_word = Panelr_Wording::term('service');
/* translators: %s: the word for a plan, lower case */
$choose_plan  = sprintf(__('Choose a %s', 'panelr-for-woocommerce'), $plan_lower);
/* translators: %s: the word for a plan, lower case */
$no_plan      = sprintf(__('No %s', 'panelr-for-woocommerce'), $plan_lower);
?>
<?php // The inline sizes keep a long plan name from pushing a box wider than a phone screen, whatever styles the theme has: each box is as wide as its row and no wider. ?>
<div class="panelr-chooser" data-panelr-chooser style="min-width:0;max-width:100%">
	<?php foreach ($fixed as $svc): ?>
		<p class="panelr-chooser__row">
			<label class="panelr-chooser__service" for="panelr-plan-<?php echo (int) $svc['id']; ?>"><?php echo esc_html($svc['name']); ?></label>
			<select id="panelr-plan-<?php echo (int) $svc['id']; ?>" name="panelr_plan[]" class="panelr-chooser__plan" style="width:0;min-width:100%;max-width:100%;box-sizing:border-box" required>
				<option value=""><?php echo esc_html($choose_plan); ?></option>
				<?php foreach ($svc['plans'] as $pl): ?>
					<option value="<?php echo (int) $pl['id']; ?>" <?php selected(in_array((int) $pl['id'], $posted, true)); ?>><?php echo esc_html($pl['text']); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
	<?php endforeach; ?>

	<?php if (count($optional) === 1): $svc = $optional[0]; ?>
		<p class="panelr-chooser__row">
			<label class="panelr-chooser__service" for="panelr-plan-<?php echo (int) $svc['id']; ?>"><?php echo esc_html($svc['name']); ?></label>
			<select id="panelr-plan-<?php echo (int) $svc['id']; ?>" name="panelr_plan[]" class="panelr-chooser__plan" style="width:0;min-width:100%;max-width:100%;box-sizing:border-box" <?php echo $must_pick ? 'required' : ''; ?>>
				<option value=""><?php echo esc_html($must_pick ? $choose_plan : $no_plan); ?></option>
				<?php foreach ($svc['plans'] as $pl): ?>
					<option value="<?php echo (int) $pl['id']; ?>" <?php selected(in_array((int) $pl['id'], $posted, true)); ?>><?php echo esc_html($pl['text']); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
	<?php elseif ($optional): ?>
		<p class="panelr-chooser__row" data-panelr-row>
			<select class="panelr-chooser__service" data-panelr-service style="width:0;min-width:100%;max-width:100%;box-sizing:border-box" aria-label="<?php echo esc_attr($service_word); ?>" <?php echo $must_pick ? 'required' : ''; ?>>
				<option value=""><?php
					if ($must_pick) {
						/* translators: %s: the word for a service, lower case */
						echo esc_html(sprintf(__('Choose a %s', 'panelr-for-woocommerce'), strtolower($service_word)));
					} elseif ($fixed) {
						/* translators: %s: the word for a service, lower case */
						echo esc_html(sprintf(__('Add another %s', 'panelr-for-woocommerce'), strtolower($service_word)));
					} else {
						echo esc_html($no_plan);
					}
				?></option>
				<?php foreach ($optional as $svc): ?>
					<option value="<?php echo (int) $svc['id']; ?>"><?php echo esc_html($svc['name']); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="panelr_plan[]" class="panelr-chooser__plan" data-panelr-plan style="width:0;min-width:100%;max-width:100%;box-sizing:border-box" aria-label="<?php echo esc_attr($plan_word); ?>" <?php echo $must_pick ? 'required' : ''; ?>>
				<option value=""><?php echo esc_html($choose_plan); ?></option>
				<?php foreach ($optional as $svc): ?>
					<optgroup label="<?php echo esc_attr($svc['name']); ?>" data-service="<?php echo (int) $svc['id']; ?>">
						<?php foreach ($svc['plans'] as $pl): ?>
							<option value="<?php echo (int) $pl['id']; ?>"><?php echo esc_html($pl['text']); ?></option>
						<?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
			</select>
		</p>
		<?php if ($more): ?>
			<p class="panelr-chooser__more" hidden>
				<button type="button" class="button" data-panelr-more><?php
					/* translators: %s: the word for a service, lower case */
					echo esc_html(sprintf(__('Add another %s', 'panelr-for-woocommerce'), strtolower($service_word)));
				?></button>
			</p>
		<?php endif; ?>
	<?php endif; ?>
</div>
