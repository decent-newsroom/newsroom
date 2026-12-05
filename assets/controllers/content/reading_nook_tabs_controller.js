import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['tab', 'panel', 'snapshot', 'section', 'filterLink', 'reset'];
    static values = { section: String, page: Number };

    switch(event) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const section = event.currentTarget.dataset.section;
        const next = this.snapshotTargets.find(snapshot => snapshot.dataset.section === section);
        const current = this.snapshotTargets.find(snapshot => snapshot.dataset.section === this.sectionValue);
        if (!next || !current) return;
        event.preventDefault();
        if (section === this.sectionValue) return;
        current.content.append(...this.panelTarget.childNodes);
        this.panelTarget.append(next.content);
        this.sectionValue = section;
        this.pageValue = Number(next.dataset.page);
        this.sectionTarget.value = section;
        for (const tab of this.tabTargets) {
            if (tab.dataset.section === section) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
        }
        for (const link of this.filterLinkTargets) {
            const url = new URL(link.href);
            url.searchParams.set('section', section);
            link.href = url.href;
        }
        const url = new URL(event.currentTarget.href);
        if (this.hasResetTarget) {
            this.resetTarget.hidden = section === 'all' && !url.searchParams.get('q')
                && !url.searchParams.get('tag') && (url.searchParams.get('timespan') || 'all') === 'all';
        }
        if (this.pageValue > 1) url.searchParams.set('page', String(this.pageValue));
        history.replaceState(history.state, '', url);
    }
}
