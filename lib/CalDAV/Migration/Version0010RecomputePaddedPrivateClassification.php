<?php

namespace ESN\CalDAV\Migration;

/**
 * A private CLASS surrounded by whitespace ("CLASS: PRIVATE ") used not to be
 * seen as private: the object was stored as " PRIVATE ", or as the CLASS of
 * another component, and served unsanitised. Run the idempotent repair of
 * version 2 again, now that the normalizer trims the value.
 */
class Version0010RecomputePaddedPrivateClassification extends Version0002RecomputePrivateOverrideClassification
{
    public function getName(): string
    {
        return '0010_recompute_padded_private_classification';
    }
}
