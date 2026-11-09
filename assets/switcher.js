(function (wp) {
    const el = wp.element.createElement;
    const { __ } = wp.i18n;
    wp.blocks.registerBlockType('corsivo/language-switcher', {
        edit: function ({ attributes, setAttributes }) {
            return el(wp.element.Fragment, null,
                el(wp.blockEditor.InspectorControls, null,
                    el(wp.components.PanelBody, { title: __('Languages', 'corsivo-multilingual') },
                        el(wp.components.ToggleControl, { label: __('Show current language', 'corsivo-multilingual'), checked: attributes.showCurrent, onChange: (showCurrent) => setAttributes({ showCurrent }) }),
                        el(wp.components.ToggleControl, { label: __('Link missing translations to the language homepage', 'corsivo-multilingual'), checked: attributes.homeFallback, onChange: (homeFallback) => setAttributes({ homeFallback }) })
                    )
                ),
                el('div', wp.blockEditor.useBlockProps(), __('Language links appear here when viewing the site.', 'corsivo-multilingual'))
            );
        },
        save: function () { return null; }
    });
})(window.wp);
