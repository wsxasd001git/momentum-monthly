<?php if (!defined('ABSPATH')) exit; ?>
<?php
$lock_lookback  = !empty($atts['lock_lookback'])  && $atts['lock_lookback']  !== '0';
$lock_holding   = !empty($atts['lock_holding'])   && $atts['lock_holding']   !== '0';
$lock_topn      = !empty($atts['lock_topn'])      && $atts['lock_topn']      !== '0';
$lock_dividends = !empty($atts['lock_dividends']) && $atts['lock_dividends'] !== '0';
$lock_skip      = !empty($atts['lock_skip'])      && $atts['lock_skip']      !== '0';
$lock_vol       = !empty($atts['lock_vol'])       && $atts['lock_vol']       !== '0';
$lock_riskadj   = !empty($atts['lock_riskadj'])   && $atts['lock_riskadj']   !== '0';
$lock_return    = !empty($atts['lock_return'])    && $atts['lock_return']    !== '0';
?>
<div id="momentum-screener-root"
     class="momentum-screener-container"
     data-lookback="<?php echo esc_attr($atts['lookback']); ?>"
     data-holding="<?php echo esc_attr($atts['holding']); ?>"
     data-topn="<?php echo esc_attr($atts['topn']); ?>"
     data-lock-lookback="<?php echo $lock_lookback ? '1':'0'; ?>"
     data-lock-holding="<?php echo $lock_holding ? '1':'0'; ?>"
     data-lock-topn="<?php echo $lock_topn ? '1':'0'; ?>"
     data-lock-dividends="<?php echo $lock_dividends ? '1':'0'; ?>"
     data-lock-skip="<?php echo $lock_skip ? '1':'0'; ?>"
     data-lock-vol="<?php echo $lock_vol ? '1':'0'; ?>"
     data-lock-riskadj="<?php echo $lock_riskadj ? '1':'0'; ?>"
     data-lock-return="<?php echo $lock_return ? '1':'0'; ?>"
     data-dividends="<?php echo esc_attr($atts['dividends']); ?>"
     data-skip="<?php echo esc_attr($atts['skip']); ?>"
     data-volfilter="<?php echo esc_attr($atts['volfilter']); ?>"
     data-maxvol="<?php echo esc_attr($atts['maxvol']); ?>"
     data-riskadj="<?php echo esc_attr($atts['riskadj']); ?>"
     data-returnfilter="<?php echo esc_attr($atts['returnfilter']); ?>"
     data-minreturn="<?php echo esc_attr($atts['minreturn']); ?>"
     data-maxreturn="<?php echo esc_attr($atts['maxreturn']); ?>"
     data-tickers="<?php echo esc_attr($atts['tickers']); ?>"
<?php if ($lock_token) : ?>
     data-lock-token="<?php echo esc_attr($lock_token); ?>"
     data-ajax-url="<?php echo esc_url($ajax_url); ?>"
     data-access-anchor="<?php echo esc_attr($atts['access_anchor']); ?>"
     data-access-url="<?php echo esc_url($atts['access_url']); ?>"
<?php endif; ?>>
    <div class="ms-loading">
        <div class="ms-spinner"></div>
        <p><?php esc_html_e('Загрузка данных...', 'momentum-month'); ?></p>
    </div>
</div>
