function openRecruitmentInbox() {
    if (location.hash !== '#guild-recruitment') return;
    const tab = document.querySelector('.space-navigation a[href="/guildes/candidatures"]');
    if (tab) location.replace(tab.href);
}
openRecruitmentInbox();
window.addEventListener('hashchange', openRecruitmentInbox);
