<script lang="ts">
import {
    Bell,
    Check,
    ChevronLeft,
    ChevronRight,
    CircleAlert,
    CircleCheck,
    Delete,
    Eye,
    EyeOff,
    History,
    House,
    Info,
    LayoutGrid,
    LoaderCircle,
    LogOut,
    RotateCcw,
    Swords,
    Trash2,
    Trophy,
    User,
    Users,
    Volume2,
    VolumeX,
    X,
} from 'lucide-vue-next';

/** The interface icons the app uses (lucide-vue-next named exports, so the build keeps only these). */
export const ICONS = {
    Home: House,
    LayoutGrid,
    Trophy,
    History,
    User,
    Users,
    Info,
    X,
    Check,
    Volume2,
    VolumeX,
    Eye,
    EyeOff,
    RotateCcw,
    ChevronLeft,
    ChevronRight,
    Delete,
    LogOut,
    CircleCheck,
    CircleAlert,
    LoaderCircle,
    Bell,
    Swords,
    Trash2,
} as const;

export type IconName = keyof typeof ICONS;
</script>

<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        name: IconName;
        /** Width and height in px. */
        size?: number;
        strokeWidth?: number;
        /** The icon's accessible name. Without one the icon is decorative and hidden from assistive tech. */
        label?: string;
    }>(),
    { size: 20, strokeWidth: 2.25, label: undefined },
);

const component = computed(() => ICONS[props.name]);
</script>

<template>
    <component
        :is="component"
        class="ui-icon"
        :size="size"
        :stroke-width="strokeWidth"
        v-bind="label ? { role: 'img', 'aria-label': label } : { 'aria-hidden': 'true' }"
        focusable="false"
    />
</template>

<style scoped>
@layer kit {
    .ui-icon {
        flex: none;
        display: inline-block;
        vertical-align: middle;
    }
}
</style>
