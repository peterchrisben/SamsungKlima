<?php

declare(strict_types=1);

/** Objects of the user that an instance uses: registered, so that Symcon shows them and warns before deleting them. */
trait SamsungKlimaReferences
{
    /** @param int[] $ids selected objects, 0 = none */
    private function SyncReferences(array $ids): void
    {
        $wanted = array_unique(array_filter($ids, static function (int $id): bool {
            return $id >= 10000;
        }));
        $known = $this->GetReferenceList();
        foreach (array_diff($known, $wanted) as $id) {
            $this->UnregisterReference($id);
        }
        foreach (array_diff($wanted, $known) as $id) {
            $this->RegisterReference($id);
        }
    }
}
