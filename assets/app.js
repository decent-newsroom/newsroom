import './bootstrap.js';
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */

// 01 - Base styles (theme, fonts, typography, reset)
import './styles/01-base/fonts.css';
import './styles/01-base/theme.css';
import './styles/01-base/design-system.css';
import './styles/01-base/spacing.css';
import './styles/01-base/reset.css';
import './styles/01-base/typography.css';

// 02 - Layout (grid, header, navigation, main content)
import './styles/02-layout/layout.css';
import './styles/02-layout/header.css';
import './styles/02-layout/shell.css';

// 03 - Components (reusable UI components)
import './styles/03-components/button.css';
import './styles/03-components/icons.css';
import './styles/03-components/tabs.css';
import './styles/03-components/cards-shared.css';
import './styles/03-components/card.css';
import './styles/03-components/card-placeholder.css';
import './styles/03-components/bookmarks.css';
import './styles/03-components/dropdown.css';
import './styles/03-components/form.css';
import './styles/03-components/article.css';
import './styles/03-components/modal.css';
import './styles/03-components/notice.css';
import './styles/03-components/spinner.css';
import './styles/03-components/a2hs.css';
import './styles/03-components/og.css';
import './styles/03-components/nostr-previews.css';
import './styles/03-components/event-preview.css';
import './styles/03-components/featured-people.css';
import './styles/reading-lists.css';
import './styles/03-components/nip05-badge.css';
import './styles/03-components/picture-event.css';
import './styles/03-components/video-event.css';
import './styles/03-components/event-single.css';
import './styles/03-components/search.css';
import './styles/03-components/image-upload.css';
import './styles/03-components/zaps.css';
import './styles/03-components/tip.css';
import './styles/03-components/back-to-top.css';
import './styles/03-components/suggest-note.css';
import './styles/03-components/article-nav.css';
import './styles/03-components/related-articles.css';
import './styles/03-components/article-actions-dropdown.css';
import './styles/03-components/article-social-actions.css';
import './styles/03-components/article-in-publications.css';
import './styles/03-components/magazine-preview.css';
import './styles/03-components/featured-unfold.css';
import './styles/03-components/follow-pack.css';
import './styles/03-components/discussed.css';
import './styles/03-components/source-badge.css';
import './styles/03-components/web-preview.css';
import './styles/03-components/updates.css';
import './styles/03-components/login-modal.css';
import './styles/03-components/zine-list.css';

// Toast notifications
import './styles/toast.css';

import './styles/advanced-metadata.css';
import './styles/media-discovery.css';

// 04 - Page-specific styles
import './styles/04-pages/landing.css';
import './styles/04-pages/author-media.css';
import './styles/04-pages/forum.css';
import './styles/04-pages/highlights.css';
import './styles/04-pages/discover.css';
import './styles/04-pages/essayist.css';
import './styles/04-pages/subscription.css';
import './styles/04-pages/magazine-wizard.css';
import './styles/04-pages/my-content.css';
import './styles/04-pages/reading-list-editor.css';
import './styles/04-pages/home-feed.css';
import './styles/04-pages/lists.css';
import './styles/04-pages/follow-packs.css';
import './styles/04-pages/curation-page.css';
import './styles/04-pages/curation-picture-grid.css';
import './styles/04-pages/curation-video-playlist.css';
import './styles/04-pages/translation-helper.css';
import './styles/04-pages/blog-journey.css';
import './styles/04-pages/profile-stats.css';
import './styles/04-pages/changelog.css';
import './styles/04-pages/roadmap.css';
import './styles/04-pages/user-search.css';
import './styles/04-pages/reading-nook.css';
import './styles/04-pages/bookshelf.css';

// 05 - Utilities (last for highest specificity)
import './styles/05-utilities/utilities.css';

const codeSelector = 'code[class*="language-"], [class*="language-"] code, code[class*="lang-"], [class*="lang-"] code';
const highlightedCode = new WeakSet();

async function highlightCode(root) {
    const blocks = Array.from(root.querySelectorAll(codeSelector)).filter((block) => !highlightedCode.has(block));
    if (blocks.length === 0) return;

    try {
        const { default: Prism } = await import('prismjs');
        for (const block of blocks) {
            if (block.isConnected && !highlightedCode.has(block)) {
                Prism.highlightElement(block);
                highlightedCode.add(block);
            }
        }
    } catch (error) {
        console.warn('Could not load syntax highlighting', error);
    }
}

highlightCode(document);
document.addEventListener('turbo:load', () => highlightCode(document));
document.addEventListener('turbo:frame-load', (event) => highlightCode(event.target));
