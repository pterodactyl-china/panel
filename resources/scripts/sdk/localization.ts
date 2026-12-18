import { useContext } from 'react';
import { useTranslation } from 'react-i18next';
import { ExtensionContext } from '@/extensions/context';

export interface ExtensionTranslation {
    locale: string;
    ready: boolean;
    t(key: string, values?: Record<string, string | number>): string;
}

/** resources/lang/<locale>/<group>.php, registered with loadExtensionTranslations(). */
export function useExtensionTranslation(group = 'messages'): ExtensionTranslation {
    const mount = useContext(ExtensionContext);

    if (!mount) {
        throw new Error('扩展翻译需要挂载在扩展中。');
    }

    if (!/^[a-z][a-z0-9_-]{0,63}$/.test(group)) {
        throw new Error('无效的扩展翻译分组。');
    }

    const namespace = `ext-${mount.extensionId}::${group}`;
    const { t, i18n, ready } = useTranslation(namespace, { useSuspense: false });

    return { locale: i18n.language, ready, t: (key, values) => t(key, { ...values, nsSeparator: false }) };
}
