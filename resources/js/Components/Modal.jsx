import { useState, useEffect } from 'react';
import { Modal as KitModal } from '@okjt/ui';

/*
 * Najenga's dialog, on the OKJT kit's Modal: the kit gives the backdrop,
 * Escape, focus (moved in, kept inside, given back) and the scroll lock;
 * Najenga draws its own panel, close button, tabs and footer inside it, in
 * the same markup and classes as before (kit 0.6: overlayClassName,
 * backdropClassName, classNames).
 */
const OVERLAY_CLASS = 'flex transform items-center overflow-y-auto px-4 py-6 transition-all sm:px-0';
const BACKDROP_CLASS = 'bg-black/80 backdrop-blur-sm';
// Najenga's widths in the kit's names (Najenga's 3xl and 4xl were a step wider).
const KIT_WIDTHS = { sm: 'sm', md: 'md', lg: 'lg', xl: 'xl', '2xl': '2xl', '3xl': '4xl', '4xl': '5xl', '7xl': '7xl' };

export default function Modal({
    children,
    show,
    isOpen,
    maxWidth = '2xl',
    closeable = true,
    onClose = () => {},
    tabs,
    title,
    subtitle,
    footer,
    // A form: the kit's card as a sheet, its title and footer pinned (see below).
    sheet = false,
}) {
    const visible = show ?? isOpen ?? false;
    const [activeTab, setActiveTab] = useState(0);
    const close = () => {
        if (closeable) {
            onClose();
        }
    };

    // Reset tab when modal closes
    useEffect(() => {
        if (!visible) setActiveTab(0);
    }, [visible]);

    const maxWidthClass = {
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
        '3xl': 'sm:max-w-4xl',
        '4xl': 'sm:max-w-5xl',
        '7xl': 'sm:max-w-7xl',
    }[maxWidth];

    const hasTabs = tabs && tabs.length > 0;

    // A form (sheet): the kit's own card, as a sheet. The title and the
    // footer's buttons stay in view and only the body scrolls; on a phone it
    // rises from the bottom, its height capped to the screen and clear of the
    // home bar. Asked for, not guessed: a preview draws its own title bar.
    if (sheet && !hasTabs) {
        return (
            <KitModal
                open={visible}
                onClose={onClose}
                closeable={closeable}
                showClose={closeable}
                sheet
                maxWidth={KIT_WIDTHS[maxWidth] ?? 'lg'}
                title={title ? <span className="font-bold text-white">{title}</span> : undefined}
                description={subtitle}
                footer={footer}
                backdropClassName={BACKDROP_CLASS}
                className="border border-white/[0.08]"
            >
                {children}
            </KitModal>
        );
    }

    return (
        <KitModal
            open={visible}
            onClose={onClose}
            closeable={closeable}
            showClose={false}
            label={title || undefined}
            overlayClassName={OVERLAY_CLASS}
            backdropClassName={BACKDROP_CLASS}
            classNames={{
                // A set width on phones too: left to its content, iOS Safari sized the
                // panel from its fields (narrow for a short form, too wide for a long option).
                panel: `mb-6 w-full min-w-0 overflow-hidden rounded-2xl shadow-2xl sm:mx-auto ${maxWidthClass} ${
                    hasTabs
                        ? 'bg-gradient-to-br from-[#1a0508]/95 via-[#120306]/95 to-[#0a0102]/95 backdrop-blur-xl border border-white/[0.06]'
                        : 'bg-surface-overlay border border-white/[0.08]'
                }`,
                body: 'contents',
            }}
        >
                        {hasTabs ? (
                            /* Phones: title, then the tabs in a row, then the content, full width.
                               From sm: tabs in a column on the left, content on the right. */
                            <div className="flex flex-col sm:flex-row sm:min-h-[520px] max-h-[90dvh]">
                                {/* Left Column - Tabs */}
                                <div className="sm:w-64 flex-shrink-0 border-b sm:border-b-0 sm:border-r border-white/[0.06] flex flex-col sm:overflow-y-auto custom-scrollbar">
                                    {title && (
                                        <div className="flex items-start gap-3 px-5 pt-5 pb-3 sm:px-6 sm:pt-7 sm:pb-5">
                                            <div className="min-w-0 flex-1">
                                                {subtitle && (
                                                    <p className="text-[11px] font-bold text-[#DC143C] capitalize mb-1.5">{subtitle}</p>
                                                )}
                                                <h3 className="text-base sm:text-lg font-bold text-white leading-tight break-words">{title}</h3>
                                            </div>
                                            {closeable && (
                                                <button
                                                    onClick={close}
                                                    aria-label="Close"
                                                    className="sm:hidden -mr-2 -mt-1 p-2 rounded-lg text-gray-400 hover:text-white hover:bg-white/10 transition"
                                                >
                                                    <i aria-hidden="true" className="fas fa-times text-sm"></i>
                                                </button>
                                            )}
                                        </div>
                                    )}
                                    <nav className="flex gap-1 overflow-x-auto px-3 pb-3 sm:block sm:flex-1 sm:overflow-visible sm:px-4 sm:pb-5 sm:space-y-1" aria-label={title ? `${title} sections` : 'Sections'}>
                                        {tabs.map((tab, idx) => (
                                            <button
                                                key={idx}
                                                type="button"
                                                onClick={() => setActiveTab(idx)}
                                                aria-current={activeTab === idx ? 'true' : undefined}
                                                className={`flex-shrink-0 whitespace-nowrap sm:w-full flex items-center gap-2 sm:gap-3 px-3.5 py-2 sm:py-2.5 rounded-xl text-sm font-medium transition-all ${
                                                    activeTab === idx
                                                        ? 'bg-white/10 text-white'
                                                        : 'text-gray-400 hover:text-gray-200 hover:bg-white/5'
                                                }`}
                                            >
                                                {tab.icon && <i aria-hidden="true" className={`fas ${tab.icon} w-5 text-center text-xs`}></i>}
                                                {tab.label}
                                            </button>
                                        ))}
                                    </nav>
                                </div>

                                {/* Right Column - Content */}
                                <div className="flex-1 flex flex-col min-w-0 min-h-0 overflow-hidden">
                                    {/* Close button (phones have it beside the title) */}
                                    {closeable && (
                                        <div className={`${title ? 'hidden sm:flex' : 'flex'} justify-end p-5 pb-0 flex-shrink-0`}>
                                            <button
                                                onClick={close}
                                                aria-label="Close"
                                                className="p-2 rounded-lg text-gray-400 hover:text-white hover:bg-white/10 transition"
                                            >
                                                <i aria-hidden="true" className="fas fa-times text-sm"></i>
                                            </button>
                                        </div>
                                    )}
                                    {/* Tab Content */}
                                    <div className="flex-1 overflow-y-auto p-5 sm:p-8 custom-scrollbar">
                                        {tabs[activeTab]?.content}
                                    </div>
                                </div>
                            </div>
                        ) : (
                            /* Simple modal (no tabs) */
                            <>
                                <div className="relative">
                                    {closeable && (
                                        <button
                                            onClick={close}
                                            aria-label="Close"
                                            className="absolute top-4 right-4 z-10 p-2 rounded-lg text-gray-400 hover:text-white hover:bg-white/10 transition"
                                        >
                                            <i aria-hidden="true" className="fas fa-times text-sm"></i>
                                        </button>
                                    )}
                                    {children}
                                </div>
                                {footer && (
                                    <div className="border-t border-white/10">
                                        {footer}
                                    </div>
                                )}
                            </>
                        )}
        </KitModal>
    );
}
