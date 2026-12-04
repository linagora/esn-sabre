<?php

namespace ESN\CalDAV\Migration;

/**
 * Versions 2 and 5 only parsed the objects whose CLASS line was written as a plain unfolded `CLASS...:PRIVATE`: a
 * private override with a folded CLASS line, a group prefix (grp.CLASS) or a quoted parameter holding a colon kept
 * its public classification. Run the repair again with a pre-selection that the parser cannot outrun.
 */
class Version0008RecomputePrivateOverrideClassificationWithLooseClassLines extends Version0002RecomputePrivateOverrideClassification
{
    public function getName(): string
    {
        return '0008_recompute_private_override_classification_with_loose_class_lines';
    }
}
