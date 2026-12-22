/**
 * User-interface strings, one dictionary per locale. Product copy does not live
 * here: it is written in `src/content/pages/*.md`.
 */
const en = {
  lang: 'en',
  skipToContent: 'Skip to content',
  nav: {
    label: 'Main',
    docs: 'Docs',
  },
  footer: {
    label: 'Footer',
    license: 'License',
    repository: 'Source on GitHub',
    licence: '© 2018 Ixaya. Manager is released under the MIT license.',
  },
  docs: {
    label: 'Documentation',
    overview: 'Overview',
    onThisPage: 'On this page',
    sections: {
      start: 'Start here',
      tutorials: 'Tutorials',
      guides: 'Guides by task',
      'use-cases': 'Use cases',
      reference: 'Reference',
      upgrading: 'Upgrading',
    },
    indexLead:
      'Every page of the documentation, in the order the framework is learned: the quickstart first, then the guide for the task in front of you.',
    indexLeadBare:
      'Every page of the documentation, in the order the framework is learned: the guide for the task in front of you.',
    quickstart: 'Quickstart',
    quickstartNote: 'Four steps from an empty directory to a running stack. Every command is the setup guide’s own.',
    quickstartStep: 'Step',
    allPages: 'All pages',
    pager: 'Previous and next',
    previous: 'Previous',
    next: 'Next',
    version: 'Version',
    versions: 'Version of the documentation',
    latest: 'Latest',
    onlyVersion: 'This site publishes the released tag it was built from, and nothing else.',
    variants: 'Choose the path that matches your project',
    copy: {
      label: 'Copy',
      done: 'Copied',
      failed: 'Copy failed',
    },
    search: {
      label: 'Search the documentation',
      placeholder: 'Search',
      hint: 'Press / to search',
      loading: 'Searching…',
      empty: 'No page matches',
      failed: 'Search is unavailable on this page',
      count: 'results',
      one: 'result',
    },
  },
  tutorials: {
    number: 'No.',
    tutorial: 'Tutorial',
    builds: 'What you build',
    time: 'Time',
    requires: 'Requires',
    minutes: 'min',
  },
  toc: {
    label: 'On this page',
  },
  notFound: {
    title: 'Page not found',
    description: 'This address is not part of the site.',
    home: 'Go to the home page',
  },
  modules: {
    contractLead: 'What a module must carry to be installed and published.',
  },
  breadcrumb: 'Breadcrumb',
};

export default en;
