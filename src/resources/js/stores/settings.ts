import { useLocalStorage } from '@vueuse/core';
import { defineStore } from 'pinia';

/** Player settings kept in this browser. Sound is off until the player turns it on (the switch in the Account sheet). */
export const useSettings = defineStore('settings', () => {
    const sound = useLocalStorage('footy-sound', false);

    function setSound(on: boolean): void {
        sound.value = on;
    }

    return { sound, setSound };
});
