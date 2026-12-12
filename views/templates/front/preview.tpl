{**
 * Storefront preview of the "Crypto payment" option for the Checkout appearance panel: only the
 * option row inside the theme's layout, so the theme's own styles apply to it. The controller builds
 * and escapes the row.
 *}
{extends file=$layout}

{block name='header'}{/block}
{block name='notifications'}{/block}
{block name='breadcrumb'}{/block}
{block name='left_column'}{/block}
{block name='right_column'}{/block}
{block name='footer'}{/block}

{block name='content'}
  {$tlypay_preview_row nofilter}
{/block}
