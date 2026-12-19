import React from 'react';
import { PageHead } from '../ui';
import { nameOf, t } from '../i18n';
import { useScope } from '../Scope';
import Signals from '../components/Signals';

const FindingsPage: React.FC = () => (
  <>
    <PageHead title={t('Trends and risks')} note={t('What is worth knowing about {0}: what is unusual, what is changing and which hazards are recorded.', [nameOf(useScope().unit)])} />
    <Signals />
  </>
);
export default FindingsPage;
