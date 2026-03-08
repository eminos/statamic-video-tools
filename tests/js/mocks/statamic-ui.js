// Mock Statamic UI components for testing
import { defineComponent, h } from 'vue';

function stub(name) {
    return defineComponent({
        name,
        props: {
            text: String,
            variant: String,
            size: String,
            icon: String,
            color: String,
            open: Boolean,
            title: String,
            label: String,
            modelValue: [String, Boolean, Number],
            inset: Boolean,
            heading: String,
            name: String,
            pill: Boolean,
            iconOnly: Boolean,
            disabled: Boolean,
            align: String,
        },
        emits: ['click', 'update:modelValue', 'update:open', 'closed'],
        setup(props, { slots }) {
            return () => h('div', { class: `mock-${name}`, 'data-text': props.text }, slots.default?.());
        },
    });
}

export const Alert = stub('Alert');
export const Badge = stub('Badge');
export const Button = stub('Button');
export const Card = stub('Card');
export const Icon = stub('Icon');
export const Panel = stub('Panel');
export const Popover = stub('Popover');
export const Separator = stub('Separator');
