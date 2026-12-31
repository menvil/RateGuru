import { describe, expect, it } from 'vitest';
import { load, loaded, stubAlpine } from '../support.js';

// Each screen's own script (resources/js/admin/pages), the components it registers by the names its view's x-data
// gives them, and the module and export each one is.
const PAGES = {
    'admin-ui-kit': { rgAdminUiKit: ['admin-ui-kit', 'adminUiKit'] },
    analytics: {
        rgAdminAnalyticsChart: ['analytics-chart', 'analyticsChart'],
        rgAdminAnalyticsChoice: ['analytics-choice', 'analyticsChoice'],
        rgAdminAnalyticsFunnels: ['analytics-funnels', 'analyticsFunnels'],
    },
    'engagement-medals': { rgAdminEngagementMedals: ['engagement-medals', 'engagementMedals'] },
    'engagement-signals': { rgAdminEngagementSignals: ['engagement-signals', 'engagementSignals'] },
    'game-content': { rgAdminGameFrameTheme: ['game-frame-theme', 'gameFrameTheme'] },
    'game-flow': {
        rgAdminGameFlowGoal: ['game-flow-goal', 'gameFlowGoal'],
        rgAdminGameFlowFlows: ['game-flow-flows', 'gameFlowFlows'],
        rgAdminGameFlowInsert: ['game-flow-insert', 'gameFlowInsert'],
        rgAdminGameFrameTheme: ['game-frame-theme', 'gameFrameTheme'],
    },
    'game-preview': { rgAdminGamePreview: ['game-preview', 'gamePreview'] },
    'project-settings': {
        rgAdminProjectSettings: ['project-settings', 'projectSettings'],
        rgAdminProjectSettingsPreset: ['project-settings', 'projectSettingsPreset'],
    },
    'push-notifications': { rgAdminPushDevice: ['push-device', 'pushDevice'] },
    'rating-group': { rgAdminScaleMap: ['rating-scales', 'scaleMap'], rgAdminScaleRuler: ['rating-scales', 'scaleRuler'] },
    reports: { rgAdminReports: ['reports', 'reports'] },
    'row-search': { rgAdminRowSearch: ['row-search', 'rowSearch'] },
    'site-texts': { rgAdminSiteTexts: ['site-texts', 'siteTexts'] },
    'studio-plan': {
        rgAdminStudioAuthorPicker: ['studio-plan', 'studioAuthorPicker'],
        rgAdminStudioMedia: ['studio-plan', 'studioMedia'],
        rgAdminStudioParentPicker: ['studio-discussion', 'studioParentPicker'],
        rgAdminStudioCommentMoment: ['studio-discussion', 'studioCommentMoment'],
        rgAdminStudioPostedSpread: ['studio-discussion', 'studioPostedSpread'],
        rgAdminStudioCommentPriority: ['studio-discussion', 'studioCommentPriority'],
        rgAdminStudioOffsetField: ['studio-offset-field', 'studioOffsetField'],
    },
    'studio-sample-library': { rgAdminStudioSampleDropzone: ['studio-sample-dropzone', 'studioSampleDropzone'] },
    'traffic-sources': { rgAdminTrafficFlaggedCell: ['traffic-flagged-cell', 'trafficFlaggedCell'] },
    'translation-center': { rgAdminTranslationCenter: ['translation-center', 'translationCenter'] },
};

describe('the admin screens’ own scripts', () => {
    it.each(Object.entries(PAGES))('%s registers its components by the names its view uses', async (page, components) => {
        const alpine = stubAlpine();

        await load(`admin/pages/${page}`);

        expect(Object.keys(alpine.factories).sort()).toEqual(Object.keys(components).sort());

        for (const [name, [module, factory]] of Object.entries(components)) {
            expect(alpine.factories[name]).toBe((await loaded(`admin/${module}`))[factory]);
        }
    });

    it.each(Object.keys(PAGES))('%s waits for Alpine where it is not there yet', async (page) => {
        await load(`admin/pages/${page}`);
        const alpine = stubAlpine();

        document.dispatchEvent(new Event('alpine:init'));

        expect(Object.keys(alpine.factories).sort()).toEqual(Object.keys(PAGES[page]).sort());
    });

    it('makes the stores a publication’s editor shares', async () => {
        const alpine = stubAlpine();

        await load('admin/pages/studio-plan');

        expect(Object.keys(alpine.stores).sort()).toEqual(['rgCommentVotes', 'rgPostVotes', 'rgStudioPost']);
    });
});
