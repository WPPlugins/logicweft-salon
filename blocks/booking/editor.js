/**
 * Editor placeholder for the logicweft-salon/booking block. Rendered on the server (BookingBlock); the editor shows a
 * placeholder only. Plain script on WordPress globals: no build step.
 */
(function (blocks, element, blockEditor, i18n) {
  var el = element.createElement;
  var __ = i18n.__;

  blocks.registerBlockType('logicweft-salon/booking', {
    edit: function () {
      return el(
        'div',
        blockEditor.useBlockProps({ className: 'logicweft-salon-booking-placeholder' }),
        el('strong', null, __('Salon booking', 'logicweft-salon')),
        el('p', null, __('The booking widget appears here on the live page.', 'logicweft-salon'))
      );
    },
    save: function () {
      return null;
    },
  });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.i18n);
